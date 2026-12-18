<?php

namespace SilverStripe\Assets\Tests;

use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\Storage\AssetStore;
use SilverStripe\Assets\Storage\AssetStoreRouter;
use SilverStripe\Assets\Tests\AssetControlExtensionLockTest\ProbeAssetStore;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Assets\Tests\AssetControlExtensionTest\VersionedObject;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\Connect\Database;
use SilverStripe\ORM\Connect\DatabaseException;
use SilverStripe\ORM\DB;
use SilverStripe\Versioned\Versioned;

class AssetControlExtensionLockTest extends SapphireTest
{
    protected $usesTransactions = false;

    protected static $extra_dataobjects = [
        VersionedObject::class,
    ];

    private const PROBE_CONNECTION = 'lockprobe';

    private ProbeAssetStore $probeStore;

    private ?Database $probeConnection = null;

    private string $table = '';

    private VersionedObject $object;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::get_conn()->getDatabaseServer() !== 'mysql') {
            $this->markTestSkipped('Row locks are only probed on MySQL and MariaDB');
        }
        Versioned::set_stage(Versioned::DRAFT);
        TestAssetStore::activate('AssetControlExtensionLockTest');
        $this->logInWithPermission('ADMIN');
        $store = Injector::inst()->get(AssetStore::class);
        $this->probeStore = new ProbeAssetStore();
        $this->probeStore->setPublicFilesystem($store->getPublicFilesystem());
        $this->probeStore->setProtectedFilesystem($store->getProtectedFilesystem());
        $this->probeStore->setPublicResolutionStrategy($store->getPublicResolutionStrategy());
        $this->probeStore->setProtectedResolutionStrategy($store->getProtectedResolutionStrategy());
        Injector::inst()->registerService($this->probeStore, AssetStore::class);
        Injector::inst()->registerService($this->probeStore, AssetStoreRouter::class);
        $config = array_merge(DB::getConfig(), ['database' => DB::get_conn()->getSelectedDatabase()]);
        $this->probeConnection = DB::connect($config, self::PROBE_CONNECTION);
        $this->object = new VersionedObject();
        $this->object->Title = 'Lock object';
        $this->object->Download->setFromString('file content', 'Documents/Lock.txt');
        $this->object->write();
        $this->object->publishSingle();
        $this->table = VersionedObject::getSchema()->tableName(VersionedObject::class);
        $this->probeStore->setProbe($this->probeConnection, $this->table, (string) $this->object->ID);
    }

    protected function tearDown(): void
    {
        if ($this->probeConnection) {
            if (DB::get_conn()->transactionDepth() > 0) {
                DB::get_conn()->transactionRollback();
            }
            $this->probeConnection->query('ROLLBACK');
            DB::query('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
        TestAssetStore::reset();
        parent::tearDown();
    }

    public function testDraftWriteLocksRecordWhileMovingFiles(): void
    {
        $this->object->Title = 'Changed';
        $this->object->write();
        $log = $this->probeStore->getProbeLog();
        $this->assertNotEmpty($log);
        $this->assertSame([], array_diff($log, ['locked']));
    }

    public function testUnpublishLocksRecordWhileMovingFiles(): void
    {
        $this->object->doUnpublish();
        $log = $this->probeStore->getProbeLog();
        $this->assertNotEmpty($log);
        $this->assertSame([], array_diff($log, ['locked']));
        $this->assertSame(AssetStore::VISIBILITY_PROTECTED, $this->object->Download->getVisibility());
    }

    public function testPublishSingleLocksRecordWhileMovingFiles(): void
    {
        $this->object->doUnpublish();
        $this->probeStore->clearProbeLog();
        $this->object->publishSingle();
        $log = $this->probeStore->getProbeLog();
        $this->assertNotEmpty($log);
        $this->assertSame([], array_diff($log, ['locked']));
        $this->assertSame(AssetStore::VISIBILITY_PUBLIC, $this->object->Download->getVisibility());
    }

    public static function provideWriteReleasesLockWithTransaction(): array
    {
        return [
            'no open transaction' => [
                'inTransaction' => false,
            ],
            'open transaction' => [
                'inTransaction' => true,
            ],
        ];
    }

    #[DataProvider('provideWriteReleasesLockWithTransaction')]
    public function testWriteReleasesLockWithTransaction(bool $inTransaction): void
    {
        $conn = DB::get_conn();
        if ($inTransaction) {
            $conn->transactionStart();
        }
        $depth = $conn->transactionDepth();
        $this->object->Title = 'Changed';
        $this->object->write();
        $this->assertSame($depth, $conn->transactionDepth());
        $this->assertSame($inTransaction, $this->probeStore->isRowLocked($this->table));
        if ($inTransaction) {
            $conn->transactionEnd();
        }
        $this->assertSame(0, $conn->transactionDepth());
        $this->assertFalse($this->probeStore->isRowLocked($this->table));
    }

    public function testDraftWriteWaitsForPublishTransactionThenCompletes(): void
    {
        DB::query('SET SESSION innodb_lock_wait_timeout = 1');
        $this->probeConnection->transactionStart();
        // A publish updates the draft row too, so a draft save already waited for this lock before the record lock
        $this->probeConnection->preparedQuery("UPDATE \"{$this->table}\" SET \"Title\" = ? WHERE \"ID\" = ?", ['Published', $this->object->ID]);
        $this->object->Title = 'Changed';
        try {
            $this->object->write();
            $this->fail('The draft write did not wait for the publish transaction');
        } catch (DatabaseException $exception) {
            $this->assertStringContainsString('Lock wait timeout', $exception->getMessage());
        }
        $this->assertSame(0, DB::get_conn()->transactionDepth());
        $this->probeConnection->transactionEnd();
        $this->object->write();
        $this->assertSame('Changed', VersionedObject::get()->byID($this->object->ID)->Title);
    }

    public function testUnpublishInTransactionLocksDraftRowBeforeLiveRow(): void
    {
        DB::query('SET SESSION innodb_lock_wait_timeout = 1');
        $this->probeConnection->transactionStart();
        $this->probeConnection->preparedQuery("SELECT \"ID\" FROM \"{$this->table}\" WHERE \"ID\" = ? FOR UPDATE", [$this->object->ID]);
        $conn = DB::get_conn();
        $conn->transactionStart();
        try {
            $this->object->doUnpublish();
            $this->fail('The unpublish did not wait for the draft row lock');
        } catch (DatabaseException $exception) {
            $this->assertStringContainsString('Lock wait timeout', $exception->getMessage());
        }
        // A publish holds the draft row and then needs the live row, so holding the live row here would deadlock
        $this->assertFalse($this->probeStore->isRowLocked($this->object->stageTable($this->table, Versioned::LIVE)));
        $conn->transactionRollback();
    }

    public static function provideDeleteFromLiveSkipsLockWhenDraftRowIsMissing(): array
    {
        return [
            'no open transaction' => [
                'inTransaction' => false,
            ],
            'open transaction' => [
                'inTransaction' => true,
            ],
        ];
    }

    #[DataProvider('provideDeleteFromLiveSkipsLockWhenDraftRowIsMissing')]
    public function testDeleteFromLiveSkipsLockWhenDraftRowIsMissing(bool $inTransaction): void
    {
        $this->object->deleteFromStage(Versioned::DRAFT);
        DB::query('SET SESSION innodb_lock_wait_timeout = 1');
        $this->probeConnection->transactionStart();
        // An uncommitted insert of the missing ID makes any lock on that ID wait, like a gap lock blocks other inserts
        $this->probeConnection->preparedQuery("INSERT INTO \"{$this->table}\" (\"ID\", \"ClassName\") VALUES (?, ?)", [$this->object->ID, VersionedObject::class]);
        $conn = DB::get_conn();
        if ($inTransaction) {
            $conn->transactionStart();
        }
        $this->object->deleteFromStage(Versioned::LIVE);
        if ($inTransaction) {
            $conn->transactionEnd();
        }
        $this->assertSame(0, $conn->transactionDepth());
        $this->assertNull(Versioned::get_by_stage(VersionedObject::class, Versioned::LIVE)->byID($this->object->ID));
    }
}
