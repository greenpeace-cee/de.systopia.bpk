<?php

/**
 * Router script for CRM_Bpk_Test_FakeSzr (PHP built-in web server).
 *
 * Records each request and answers with the next queued response, or with the
 * default response once the queue is empty.
 */

$dir = getenv('BPK_FAKE_SZR_DIR');
file_put_contents($dir . '/requests.jsonl', json_encode([
  'method' => $_SERVER['REQUEST_METHOD'],
  'uri' => $_SERVER['REQUEST_URI'],
  'headers' => array_change_key_case(getallheaders(), CASE_LOWER),
  'body' => file_get_contents('php://input'),
]) . "\n", FILE_APPEND);

$queue = json_decode(file_get_contents($dir . '/queue.json'), TRUE);
if (empty($queue)) {
  $response = json_decode(file_get_contents($dir . '/default.json'), TRUE);
}
else {
  $response = array_shift($queue);
  file_put_contents($dir . '/queue.json', json_encode($queue));
}
http_response_code($response['status']);
header('Content-Type: text/xml; charset=utf-8');
echo $response['body'];
