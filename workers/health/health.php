<?php
declare(strict_types=1);

// Atualiza saúde dos processadores a cada TICK_MS (padrão: 5000ms)

use Swoole\Timer;

$redisHost  = getenv('REDIS_HOST') ?: 'redis';
$redisPort  = (int)(getenv('REDIS_PORT') ?: 6379);
$ppDefault  = rtrim(getenv('PP_DEFAULT')  ?: 'http://payment-processor-default:8080', '/');
$ppFallback = rtrim(getenv('PP_FALLBACK') ?: 'http://payment-processor-fallback:8080', '/');
$tickMs     = (int)(getenv('TICK_MS') ?: 5000);

$r = new Redis();
$r->connect($redisHost, $redisPort, 0.5);
$r->setOption(Redis::OPT_READ_TIMEOUT, 0.3);

fwrite(STDERR, "[health] tick={$tickMs}ms\n");

Timer::tick($tickMs, function() use ($r,$ppDefault,$ppFallback) {
  foreach ([
    ['name'=>'default','base'=>$ppDefault],
    ['name'=>'fallback','base'=>$ppFallback],
  ] as $p) {
    $name = $p['name']; $base = $p['base'];
    $ok = false; $val = ['failing'=>true, 'min'=>999999];

    $url = $base.'/payments/service-health';
    [$code,$body] = http_get($url, 120);
    if ($code === 200 && $body) {
      $j = json_decode($body, true);
      if (is_array($j)) {
        $ok = true;
        $val = [
          'failing' => !empty($j['failing']),
          'min'     => (int)($j['minResponseTime'] ?? 999999),
        ];
      }
    }
    $enc = json_encode($val);
    $r->multi()
      ->setex("hc:$name:live", 6, $enc)   // TTL 6s
      ->set("hc:$name:last", $enc)
      ->exec();
    fwrite(STDERR, "[health] {$name} ".($ok?'ok':'fail')." min={$val['min']}\n");
  }
});

function http_get(string $url, int $timeoutMs): array {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT_MS => 80,
    CURLOPT_TIMEOUT_MS => $timeoutMs,
  ]);
  $resp = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  return [$code, $resp ?: null];
}

Swoole\Event::wait();