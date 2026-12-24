<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Most tests are about people who trust each other; what waits for its user is tested in OutboxTest
        config(['nomeat.default_trust' => 'own', 'nomeat.open_groups' => true]);
    }
}
