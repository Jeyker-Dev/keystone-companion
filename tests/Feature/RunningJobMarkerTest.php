<?php

use App\Services\ConfigStore;
use App\Services\Update\RunningJobMarker;

beforeEach(function (): void {
    $this->markerDataDir = createTempTestDir('keystone-companion-marker');
    $this->markerStore = new ConfigStore(null, $this->markerDataDir);
    $this->marker = new RunningJobMarker($this->markerStore);
});

afterEach(function (): void {
    removeTempTestDir($this->markerDataDir ?? null);
});

it('reports busy while this process holds the marker and clears it when the job ends', function (): void {
    expect($this->marker->isBusy())->toBeFalse();

    $this->marker->sync(true);
    expect($this->marker->isBusy())->toBeTrue();

    $this->marker->sync(false);
    expect($this->marker->isBusy())->toBeFalse()
        ->and(file_exists($this->markerDataDir.'/active-job.json'))->toBeFalse();
});

it('treats a marker left by a process that no longer exists as not busy', function (): void {
    file_put_contents($this->markerDataDir.'/active-job.json', json_encode(['pid' => 2147483646]));

    expect($this->marker->isBusy())->toBeFalse();
});
