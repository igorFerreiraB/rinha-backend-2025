<?php
declare(strict_types=1);

use Swoole\Timer;

$redisHost  = getenv('REDIS_HOST') ?: 'redis';
$redisPort  = (int)(getenv('REDIS_PORT') ?: 6379);
$ppDefault  = rtrim(getenv('PP_DEFAULT')  ?: 'http://payment-processor-default:8080', '/');
$ppFallback = rtrim(getenv('PP_FALLBACK') ?: 'http://payment-processor-fallback:8080', '/');
$tickMs     = max(5000, (int)(getenv('TICK_MS') ?: 5000)); // 1 req/5s (limite do PP)

$redis = new Redis();
$redis->connect($redisHost, $redisPort, 0.5);
$redis->setOption(Redis::OPT_READ_TIMEOUT, 0.5);

fwrite(STDERR, "[health] tick={$tickMs}ms\n");

Timer::tick($tickMs, function() use ($redis, $ppDefault, $ppFallback) {
  checkOne($redis, 'default',  $ppDefault.'/payments/service-health');
  checkOne($redis, 'fallback', $ppFallback.'/payments/service-health');
});

function checkOne(Redis $redis, string $name, string $url): void {
  [$code, $body] = http_get($url, 120);
  if ($code === 200 && $body) {
    $j = json_decode($body, true);
    if (is_array($j)) {
      $val = [
        'failing' => !empty($j['failing']),
        'min'     => (int)($j['minResponseTime'] ?? 999999),
      ];
      $enc = json_encode($val);
      // live: TTL curto; last: último bom
      $redis->multi()
        ->setex("hc:$name:live", 6, $enc)
        ->set("hc:$name:last", $enc)
        ->exec();
      fwrite(STDERR, "[health] {$name} ok min={$val['min']}\n");
      return;
    }
  }

  $last = $redis->get("hc:$name:last");
  if ($last) {
    $redis->setex("hc:$name:live", 6, $last);
    fwrite(STDERR, "[health] {$name} fail (using last)\n");
  } else {
    $fallback = json_encode(['failing'=>true, 'min'=>999999]);
    $redis->setex("hc:$name:live", 6, $fallback);
    fwrite(STDERR, "[health] {$name} fail (no last)\n");
  }
}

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

// Mantém o processo vivo
Swoole\Event::wait();