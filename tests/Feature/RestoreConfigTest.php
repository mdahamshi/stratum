<?php

test('stack_up_timeout_seconds config key exists and matches env override', function () {
    expect(config('restore.stack_up_timeout_seconds'))
        ->toBeInt()
        ->and(config('restore.stack_up_timeout_seconds'))
        ->toBe((int) env('RESTORE_STACK_UP_TIMEOUT_SECONDS', 300));
});
