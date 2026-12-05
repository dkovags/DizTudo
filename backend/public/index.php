<?php
declare(strict_types=1);

// Front controller: toda requisição para a API passa por aqui (ver .htaccess).
require __DIR__ . '/../src/bootstrap.php';

use DizTudo\App;
use DizTudo\Application\Config;
use DizTudo\Http\Request;

ini_set('display_errors', '0');
$config = Config::carregar(__DIR__ . '/../config/config.php');
$app = new App($config);
$app->tratar(Request::doAmbiente((string)$config->get('app.base_path', '')))->enviar();
