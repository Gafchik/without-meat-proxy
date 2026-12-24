<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The second check of creators is tested in AccountTest.
        // Most tests are about people who trust each other; what waits for its user is tested in OutboxTest,
        // and how it goes without waiting, as on a new server, in HandsFreeTest
        config(['nomeat.default_trust' => 'own', 'nomeat.open_groups' => true, 'nomeat.owners_second_check' => false, 'nomeat.hands_free' => false]);
    }
}
