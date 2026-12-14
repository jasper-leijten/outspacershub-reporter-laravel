<?php

use Outspacers\HubReporter\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/** The signing vectors shared with the Hub (a byte-for-byte copy of its signing-vectors.json). */
function vectors(): array
{
    return json_decode(file_get_contents(__DIR__.'/Fixtures/signing-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
}
