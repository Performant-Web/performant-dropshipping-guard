<?php
/**
 * Test-only translation writer (tests/e2e/org/textdomain.spec.ts): writes a de_DE .mo catalogue with one
 * string, our screen's heading, to the path given as the argument, for
 * `wp eval-file <this file> <path>`. tests/ never ships (.distignore).
 *
 * A .mo file is the format WordPress reads for plugin translations here; a PHP (.l10n.php) catalogue
 * loaded without error but translated nothing in the dev image.
 *
 * @package Performant\DropshippingGuard
 */

$original    = 'Dropshipping Guard';
$translation = 'Dropshipping Guard (de)';

// GNU gettext MO: magic, revision, string count, original and translation table offsets, hash size and
// offset (none), then one (length, offset) pair per table, then the strings, each NUL-terminated.
$mo = pack( 'V*', 0x950412de, 0, 1, 28, 36, 0, 44 )
	. pack( 'V2', strlen( $original ), 44 )
	. pack( 'V2', strlen( $translation ), 44 + strlen( $original ) + 1 )
	. $original . "\0" . $translation . "\0";

file_put_contents( $args[0], $mo );
