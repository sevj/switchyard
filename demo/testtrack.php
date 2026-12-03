<?php

declare(strict_types=1);

use Switchyard\Demo\Simulated\LooplineApi;
use Testtrack\Testtrack;

// The APIs Testtrack plays for the demo (the "testtrack" service): http://localhost:8100/_testtrack
return static function (Testtrack $testtrack): void {
    $testtrack->api('loopline', new LooplineApi());
};
