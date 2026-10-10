<?php

use App\Services\Backup\DestinationCheckResult;
use App\Services\Backup\DestinationConnectionTester;

it('bindProbeTester registers the real DestinationConnectionTester class key in the container and returns the same double', function (): void {
    $result = DestinationCheckResult::initialized();
    $calls = [];

    $tester = bindProbeTester($result, $calls);

    $this->assertSame($tester, app(DestinationConnectionTester::class));
    $this->assertCount(0, $calls);
});
