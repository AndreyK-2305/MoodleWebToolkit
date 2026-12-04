<?php

namespace App\Jobs;

use App\Domain\Remote\RemoteConsolidationUpgrade;
use App\Models\Execution;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class UpgradeRemoteConsolidator implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public int $uniqueFor = 960;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $executionId, public readonly int $actorId, public readonly string $targetKey = RemoteConsolidationUpgrade::TARGET) {}

    public function uniqueId(): string
    {
        return 'engine-upgrade:'.$this->executionId;
    }

    public function handle(RemoteConsolidationUpgrade $upgrade): void
    {
        $upgrade->prepare(Execution::findOrFail($this->executionId), User::findOrFail($this->actorId), $this->targetKey);
    }

    public function failed(?Throwable $exception): void
    {
        if ($execution = Execution::find($this->executionId)) {
            app(RemoteConsolidationUpgrade::class)->record($execution, 'FAILED', 'La preparación se interrumpió. Puede reintentar conservando los datos del destino.');
        }
    }
}
