<?php

declare(strict_types=1);

PHP_SAPI === 'cli' || exit;
$root = dirname(__DIR__, 5);
require_once $root . '/load.php';
$di = include $root . '/di.php';
$di['translate']();
$service = $di['mod_service']('Invoice', 'PayGateway');
$errors = 0;
foreach ($di['db']->find('PayGateway', 'gateway = ? AND enabled = 1', ['Stapleportcollect']) as $gateway) {
    $errors += $service->getPaymentAdapter($gateway)->scan();
}
exit($errors ? 1 : 0);
