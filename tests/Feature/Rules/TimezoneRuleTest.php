<?php

use App\Rules\Timezone;
use Illuminate\Support\Facades\Validator;

it('validates timezone values', function () {
    foreach ([null, ''] as $value) {
        $validator = Validator::make(['timezone' => $value], ['timezone' => [new Timezone]]);

        expect($validator->fails())->toBeFalse();
    }

    foreach (['UTC', 'Asia/Jerusalem'] as $value) {
        $validator = Validator::make(['timezone' => $value], ['timezone' => [new Timezone]]);

        expect($validator->fails())->toBeFalse();
    }

    $validator = Validator::make(['timezone' => 'il'], ['timezone' => [new Timezone]]);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('timezone'))->toBe('Use an IANA timezone, e.g. Asia/Jerusalem or UTC');
});
