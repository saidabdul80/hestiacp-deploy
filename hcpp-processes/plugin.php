<?php
/**
 * Plugin Name: Processes
 * Description: Manage background processes (supervisor daemons) and the scheduler (cron) for your sites,
 *              from the HestiaCP UI. Each Hestia user manages processes for their own web domains only.
 * License: AGPL-3.0
 */

global $hcpp;
require_once( dirname(__FILE__) . '/processes.php' );

$hcpp->register_install_script( dirname(__FILE__) . '/install' );
$hcpp->register_uninstall_script( dirname(__FILE__) . '/uninstall' );
