<?php
/**
 * Constants PHPStan cannot see (defined by wp-config.php at runtime).
 *
 * @package Hooksmith
 */

define( 'HKSM_VERSION', '0.1.0' );
define( 'HKSM_FILE', __DIR__ . '/../hooksmith.php' );
define( 'HKSM_DIR', dirname( __DIR__ ) . '/' );
define( 'COOKIEPATH', '/' );
define( 'DB_NAME', 'wordpress' );
