<?php

/**
 * A local HTTP server standing in for the SZR (Stammzahlenregister) SOAP service.
 *
 * Runs PHP's built-in web server with fake-szr-router.php, which records every
 * request. Responses are queued with resolve() and fault(); when the queue is
 * empty, the server answers with a fault F230 (no match).
 */
class CRM_Bpk_Test_FakeSzr {

  /**
   * @var resource
   */
  private $process;

  /**
   * @var string
   */
  private $dir;

  /**
   * @var int
   */
  private $port;

  public function __construct() {
    $this->dir = sys_get_temp_dir() . '/bpk-fake-szr-' . bin2hex(random_bytes(6));
    mkdir($this->dir);
    $this->port = self::findFreePort();
    $command = [
      PHP_BINARY, '-S', "127.0.0.1:{$this->port}", __DIR__ . '/fake-szr-router.php',
    ];
    $command = implode(' ', array_map('escapeshellarg', $command));
    $env = ['BPK_FAKE_SZR_DIR' => $this->dir] + getenv();
    $this->process = proc_open('exec ' . $command, [
      0 => ['file', '/dev/null', 'r'],
      1 => ['file', $this->dir . '/server.log', 'a'],
      2 => ['file', $this->dir . '/server.log', 'a'],
    ], $pipes, NULL, $env);
    // Also stop the server if PHPUnit exits without tearDownAfterClass().
    register_shutdown_function([$this, 'stop']);
    try {
      $this->waitUntilReady();
    }
    catch (RuntimeException $e) {
      $log = (string) @file_get_contents($this->dir . '/server.log');
      $this->stop();
      throw new RuntimeException($e->getMessage() . ': ' . $log);
    }
    $this->reset();
  }

  public function getUrl(): string {
    return "http://127.0.0.1:{$this->port}/szr";
  }

  /**
   * Clear recorded requests and queued responses.
   */
  public function reset(): void {
    @unlink($this->dir . '/requests.jsonl');
    file_put_contents($this->dir . '/queue.json', '[]');
    file_put_contents($this->dir . '/default.json', json_encode(
      self::faultResponse('F230', 'Default response of the fake SZR')
    ));
  }

  /**
   * Queue a successful GetBPK response.
   */
  public function resolve(string $bpk, string $vbpk): void {
    $this->queue([
      'status' => 200,
      'body' => '<?xml version="1.0" encoding="UTF-8"?>'
      . '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/">'
      . '<soapenv:Body><szr:GetBPKResponse xmlns:szr="urn:SZRServices">'
      . '<szr:GetBPKReturn>' . htmlspecialchars($bpk) . '</szr:GetBPKReturn>'
      . '<szr:FremdBPK><szr:BereichsKennung>urn:publicid:gv.at:cdid+SA</szr:BereichsKennung>'
      . '<szr:FremdBPK>' . htmlspecialchars($vbpk) . '</szr:FremdBPK></szr:FremdBPK>'
      . '</szr:GetBPKResponse></soapenv:Body></soapenv:Envelope>',
    ]);
  }

  /**
   * Queue a SOAP fault.
   *
   * @param string|null $code
   *   SZR error code like F230. The fault code is sent as "p344:<code>".
   *   NULL sends the SOAP fault code "soapenv:Server".
   * @param string $message
   */
  public function fault(?string $code, string $message = 'Fault from the fake SZR'): void {
    $this->queue(self::faultResponse($code, $message));
  }

  /**
   * Number of queued responses not requested yet.
   */
  public function getQueueLength(): int {
    return count(json_decode(file_get_contents($this->dir . '/queue.json'), TRUE));
  }

  /**
   * Requests received since the last reset().
   *
   * @return array[]
   *   Each with keys method, uri, headers (lowercase names) and body.
   */
  public function getRequests(): array {
    $file = $this->dir . '/requests.jsonl';
    if (!file_exists($file)) {
      return [];
    }
    $lines = array_filter(explode("\n", file_get_contents($file)));
    return array_map(function ($line) {
      return json_decode($line, TRUE);
    }, array_values($lines));
  }

  /**
   * The person data of each GetBPK request since the last reset().
   *
   * @return array[]
   *   Each with keys GivenName, FamilyName, DateOfBirth and PostalCode
   *   (NULL if not sent).
   */
  public function getLookups(): array {
    $lookups = [];
    foreach ($this->getRequests() as $request) {
      $xpath = self::xpath($request['body']);
      $lookup = [];
      foreach (['GivenName', 'FamilyName', 'DateOfBirth', 'PostalCode'] as $element) {
        $nodes = $xpath->query("//*[local-name()='GetBPK']//*[local-name()='{$element}']");
        $lookup[$element] = $nodes->length ? $nodes->item(0)->textContent : NULL;
      }
      $lookups[] = $lookup;
    }
    return $lookups;
  }

  /**
   * Parse a request body for XPath queries.
   */
  public static function xpath(string $body): DOMXPath {
    $document = new DOMDocument();
    if (!$document->loadXML($body)) {
      throw new RuntimeException("Request body is not XML: {$body}");
    }
    return new DOMXPath($document);
  }

  public function stop(): void {
    if (is_resource($this->process)) {
      proc_terminate($this->process);
      proc_close($this->process);
    }
    if (is_dir($this->dir)) {
      foreach (glob($this->dir . '/*') as $file) {
        unlink($file);
      }
      rmdir($this->dir);
    }
  }

  private function queue(array $response): void {
    $queue = json_decode(file_get_contents($this->dir . '/queue.json'), TRUE);
    $queue[] = $response;
    file_put_contents($this->dir . '/queue.json', json_encode($queue));
  }

  private static function faultResponse(?string $code, string $message): array {
    $faultCode = $code === NULL
      ? 'soapenv:Server'
      : 'p344:' . htmlspecialchars($code);
    return [
      'status' => 500,
      'body' => '<?xml version="1.0" encoding="UTF-8"?>'
      . '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/">'
      . '<soapenv:Body><soapenv:Fault>'
      . '<faultcode xmlns:p344="http://reference.e-government.gv.at/namespace/szr/">' . $faultCode . '</faultcode>'
      . '<faultstring>' . htmlspecialchars($message) . '</faultstring>'
      . '</soapenv:Fault></soapenv:Body></soapenv:Envelope>',
    ];
  }

  private static function findFreePort(): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($socket, FALSE);
    fclose($socket);
    return (int) substr($name, strrpos($name, ':') + 1);
  }

  private function waitUntilReady(): void {
    for ($i = 0; $i < 50; $i++) {
      if (!proc_get_status($this->process)['running']) {
        throw new RuntimeException('Fake SZR exited');
      }
      $connection = @fsockopen('127.0.0.1', $this->port);
      if ($connection) {
        fclose($connection);
        return;
      }
      usleep(100000);
    }
    throw new RuntimeException('Fake SZR did not start');
  }

}
