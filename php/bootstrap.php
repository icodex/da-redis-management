<?php

global $_POST, $_GET;

$queryString = getenv('QUERY_STRING');
$postString = getenv('POST');
parse_str($queryString === false ? '' : $queryString, $_GET);
parse_str($postString === false ? '' : $postString, $_POST);

require_once dirname(__DIR__) . '/php/Controllers/RedisController.php';
?>