<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/public_progress.php';
try {
    publish_public_progress();
    echo "Published a public aggregate to private/public_progress.json. No private identities or recordings were exported.\n";
    exit(0);
}catch(Throwable $error){
    fwrite(STDERR,'ERROR: '.get_class($error).' - '.$error->getMessage()."\n");
    exit(1);
}
