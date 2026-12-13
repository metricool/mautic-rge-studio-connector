<?php

declare(strict_types=1);

$infectionWorker = getenv('TEST_TOKEN');
if (false !== getenv('INFECTION') && false !== $infectionWorker && '' !== $infectionWorker) {
    $workerDatabase = (getenv('DB_NAME') ?: 'mautictest').'_'.$infectionWorker;
    putenv('DB_NAME='.$workerDatabase);
    $_ENV['DB_NAME']    = $workerDatabase;
    $_SERVER['DB_NAME'] = $workerDatabase;
}

require __DIR__.'/../../../vendor/autoload.php';
