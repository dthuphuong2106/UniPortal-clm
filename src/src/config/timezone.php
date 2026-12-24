<?php
/**
 * UniPortal – application timezone.
 * XAMPP ships with a Europe/* default in php.ini, which made every NOW() and
 * date() value (submission time, deadlines, "overdue" checks) run hours behind
 * Vietnam time. Setting it here fixes it for the whole app, whatever php.ini says.
 * get_db() then aligns the MySQL session timezone with this value.
 */
if (!defined('UNIPORTAL_TIMEZONE')) {
    define('UNIPORTAL_TIMEZONE', 'Asia/Ho_Chi_Minh');
}
date_default_timezone_set(UNIPORTAL_TIMEZONE);
