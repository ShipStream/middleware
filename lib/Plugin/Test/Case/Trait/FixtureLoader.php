<?php

/**
 * JSON fixture loader for Plugin / Integration test cases.
 */
trait Plugin_Test_Case_Trait_FixtureLoader
{
    /**
     * Load a JSON fixture file and return the decoded object.
     */
    protected function loadFixtureJson(string $path): object
    {
        return json_decode(file_get_contents($path), FALSE, 512, JSON_THROW_ON_ERROR);
    }
}
