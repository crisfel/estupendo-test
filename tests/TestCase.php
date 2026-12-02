<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    // El perfil TEST usa APP_ENV=TEST (no `testing`). Las pruebas con base de
    // datos deben usar DatabaseTransactions; RefreshDatabase está prohibido
    // porque ejecuta migrate:fresh.
}
