<?php

namespace SilverStripe\Assets\Tests\AssetControlExtensionLockTest;

use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\Connect\DatabaseException;
use SilverStripe\ORM\Connect\Database;

/**
 * Records whether the row of a record is locked by another connection whenever a file changes visibility
 */
class ProbeAssetStore extends TestAssetStore implements TestOnly
{
    private ?Database $probeConnection = null;

    private string $probeTable = '';

    private string $probeID = '';

    /**
     * @var string[]
     */
    private array $probeLog = [];

    public function setProbe(Database $probeConnection, string $probeTable, string $probeID): static
    {
        $this->probeConnection = $probeConnection;
        $this->probeTable = $probeTable;
        $this->probeID = $probeID;
        $this->probeLog = [];
        return $this;
    }

    /**
     * @return string[]
     */
    public function getProbeLog(): array
    {
        return $this->probeLog;
    }

    public function clearProbeLog(): static
    {
        $this->probeLog = [];
        return $this;
    }

    public function publish($filename, $hash)
    {
        $this->probeRowLock();
        return parent::publish($filename, $hash);
    }

    public function protect($filename, $hash)
    {
        $this->probeRowLock();
        return parent::protect($filename, $hash);
    }

    /**
     * Check whether another connection holds a lock on the probed record's row in the given table
     */
    public function isRowLocked(string $table): bool
    {
        $sql = sprintf('SELECT "ID" FROM "%s" WHERE "ID" = %d FOR UPDATE NOWAIT', $table, $this->probeID);
        try {
            $this->probeConnection->query($sql);
            return false;
        } catch (DatabaseException $exception) {
            return true;
        }
    }

    private function probeRowLock(): void
    {
        if (!$this->probeConnection) {
            return;
        }
        $this->probeLog[] = $this->isRowLocked($this->probeTable) ? 'locked' : 'free';
    }
}
