<?php

/**
 * Stands in for the core plugin's cardanoPress(), reporting the version in $GLOBALS['cardanoPressVersion']
 * and the settings in $GLOBALS['cardanoPressOptions'].
 *
 * Load it only in a test that runs in its own process: no later test may find cardanoPress() defined.
 *
 * @package ThemePlate
 */

function cardanoPress(): object
{
    return new class {
        public function getData(string $key): string
        {
            return 'Version' === $key ? $GLOBALS['cardanoPressVersion'] : '';
        }

        /** @return mixed */
        public function option(string $key)
        {
            return $GLOBALS['cardanoPressOptions'][$key] ?? '';
        }
    };
}
