<?php

declare(strict_types=1);

use NiekNijland\AlbertHeijn\Tests\GoldenCases;

require __DIR__.'/../vendor/autoload.php';

foreach (GoldenCases::all() as $name => $json) {
    file_put_contents(__DIR__.'/../golden/'.$name, $json);
    echo 'wrote golden/'.$name.' ('.strlen($json)." bytes)\n";
}
