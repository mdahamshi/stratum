<?php

test('guest can visit the welcome page', function () {
    $response = $this->get('/');

    $response->assertOk();
    $response->assertSee('Recover with confidence');
    $response->assertDontSee('laravel.com');
    $response->assertDontSee('livewire-starter-kit');
});
