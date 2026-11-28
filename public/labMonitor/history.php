<?php
declare(strict_types=1);

require __DIR__.'/secure.php';

use Cowprod\DevMcp\LabMonitor\History;

header('Content-Type: application/json; charset=utf-8');
try {
    if (!is_string($_GET['equipment']??null) || !is_string($_GET['period']??null))
        throw new InvalidArgumentException('Paramètres d’historique invalides');
    echo json_encode(History::read($aLabConfig,$_GET['equipment'],$_GET['period'],time()),JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    echo '{"error":"historique_indisponible"}';
} catch (Throwable $error) {
    error_log('Lab Monitor historique : '.$error::class);
    http_response_code(503);
    echo '{"error":"historique_indisponible"}';
}
