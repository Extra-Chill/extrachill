<?php
/**
 * Bootstrap for the host tests, which only read files. It defines no WordPress functions.
 *
 * Anything that needs WordPress belongs in tests/Managed/ (phpunit-managed.xml.dist).
 *
 * @package ExtraChillShop
 */

error_reporting( E_ALL ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.DevelopmentFunctions -- Host tests report everything.
