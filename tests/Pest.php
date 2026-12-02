<?php

use React\EventLoop\Loop;
use Tests\TestCase;

uses(TestCase::class)->in('Feature');

register_shutdown_function(static fn () => Loop::stop());
