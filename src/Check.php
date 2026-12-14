<?php

namespace Outspacers\HubReporter;

interface Check
{
    /** The check's result, or null when it does not apply here (the report then leaves it out). */
    public function run(): ?CheckResult;
}
