<?php

// Self-check without GLPI: php tests/ajax_test.php
// An <img> in a ticket (a bare GET) must not change notifications.

namespace GlpiPlugin\Notifier {
    class Notification
    {
        public static function __callStatic($name, $args) { return $GLOBALS['changed'] = true; }
    }
}

namespace {
    define('GLPI_ROOT', __DIR__);

    class Session
    {
        public static function checkLoginUser() {}
        public static function getLoginUserID() { return 7; }
    }
    class QuerySubQuery { public function __construct($query) {} }

    $DB = new class {
        public function update($table, $set, $where) { return $GLOBALS['changed'] = true; }
    };

    ob_start();
    $files = glob(__DIR__ . '/../ajax/mark*.php');
    $failed = count($files) !== 6;
    foreach ($files as $file) {
        foreach ([['GET', '', false], ['GET', 'XMLHttpRequest', true], ['POST', '', true]] as [$method, $header, $expected]) {
            $_SERVER['REQUEST_METHOD']        = $method;
            $_SERVER['HTTP_X_REQUESTED_WITH'] = $header;
            $changed = false;
            (function () use ($file) { include $file; })();
            if ($changed !== $expected) {
                $failed = true;
                fwrite(STDERR, 'FAIL ' . basename($file) . " $method $header\n");
            }
        }
    }
    ob_end_clean();
    echo $failed ? '' : "ok\n";
    exit($failed ? 1 : 0);
}
