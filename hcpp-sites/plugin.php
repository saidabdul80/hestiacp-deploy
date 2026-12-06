<?php
/**
 * Plugin Name: Sites
 * Description: Forge-style site management for HestiaCP: add sites (Laravel, Symfony, WordPress, PHP,
 *              Next.js, Nuxt, Node, static and SPA builds) from a git repository, switch branches,
 *              edit the deploy script and .env, deploy with one click or a webhook, and see every
 *              deployment's log. Each Hestia user manages their own web domains only.
 * License: AGPL-3.0
 */

global $hcpp;
require_once( dirname(__FILE__) . '/sites.php' );

$hcpp->register_install_script( dirname(__FILE__) . '/install' );
$hcpp->register_uninstall_script( dirname(__FILE__) . '/uninstall' );
