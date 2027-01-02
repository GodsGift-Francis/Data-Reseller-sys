<?php

declare(strict_types=1);
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
 | Every test under tests/Feature runs against the full Laravel application
 | (so config, the container, and helpers like seed() and get() exist) and a
 | fresh in-memory database migrated per test (RefreshDatabase). Without this
 | file, Pest tests run bare, with no app booted, which is why "config does not
 | exist" and "undefined method seed()" appear everywhere.
 */

uses(
    TestCase::class,
    RefreshDatabase::class,
)->in('Feature');
