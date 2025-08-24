<?php
declare(strict_types=1);

// Consome fila (Redis) e processa pagamentos nos processors.
// Estratégia: preferir default se saudável; senão fallback; senão default mesmo.

use Swoole\Runtime;
use Swoole\Coroutine;

const KEY_Q           = 'q:payments';
const KEY_CNT_PREFIX  = 'cnt:';          // cnt:default / cnt:fallback
const KEY_SUM_PREFIX  = 'sum_cents:';    // sum_cents:default / sum_cents:fallback
const KEY_Z_PREFIX    = 'z:';            // z:default / z:fallback

$redisHost  = getenv('REDIS_HOST') ?: 'redis';
$redisPort  = (int)(getenv('REDIS_PORT') ?: 6379);
$ppDefault  = rtrim(getenv('PP_DEFAULT')  ?: 'http://payment-processor-default:8080', '/');
$ppFallback = rtrim(getenv('PP_FALLBACK') ?: 'http://payment-processor-fallback:8080', '/');
$workers    = max(1, (int)(getenv('WORKERS') ?: 8));

$r = new Redis();
$r->connect($redisHost, $redisPort, 0.5);
$r->setOption(Redis::OPT_READ_TIMEOUT, 0.5);

fwrite(STDERR, "[pay] workers=$workers\n");

Runtime::enableCoroutine(true);

for ($i=0; $i<$workers; $i++) {
  Coroutine::create(function() use ($r,$ppDefault,$ppFallback,$i) {
    while (true) {
      // BRPOP com timeout curto pra liberar o loop
      $item = $r->brPop([KEY_Q], 1);
      if ($item === null || $item === false) { continue; }

      $msg = $item[1] ?? '';
      $job = json_decode($msg, true);
      if (!is_array($job)) { continue; }

      $cid    = $job['correlationId'] ?? null;
      $amount = $job['amount'] ?? null;
      $epoch  = $job['epoch'] ?? time();
      $reqAt  = $job['requestedAt'] ?? gmdate('Y-m-d\TH:i:s.000\Z', (int)$epoch);

      if (!$cid || $amount === null) { continue; }

      // se já concluído, ignora (idempotência)
      if (!$r->set("done:$cid", '1', ['nx'])) {
        continue;
      }

      // decide processor pela saúde (preferir default)
      $pick = choose_processor($r, $ppDefault, $ppFallback);

      $payload = json_encode([
        'correlationId' => $cid,
        'amount'        => $amount,
        'requestedAt'   => $reqAt,
      ], JSON_UNESCAPED_SLASHES);

      $ok = try_post($pick, $payload);
      if (!$ok) {
        $alt = ($pick['name']==='default')
          ? ['name'=>'fallback','url'=>$ppFallback]
          : ['name'=>'default','url'=>$ppDefault];
        $ok = try_post($alt, $payload);
        if ($ok) finalize($r, $cid, (int)round($amount*100), $alt['name'], (int)$epoch);
      } else {
        finalize($r, $cid, (int)round($amount*100), $pick['name'], (int)$epoch);
      }

      if (!$ok) {
        // ambos falharam: apaga "done" para permitir reprocessamento futuro
        $r->del("done:$cid");
      }
    }
  });
}

Swoole\Event::wait();

// -------- helpers --------

function choose_processor(Redis $r, string $def, string $fb): array {
  $hDef = health_read($r, 'default');
  if (!$hDef['failing']) return ['name'=>'default', 'url'=>$def];
  $hFb  = health_read($r, 'fallback');
  if (!$hFb['failing'])  return ['name'=>'fallback','url'=>$fb];
  return ['name'=>'default', 'url'=>$def]; // ambos ruins: tenta default
}

function health_read(Redis $r, string $name): array {
  if ($js = $r->get("hc:$name:live")) {
    $v = json_decode($js, true); if (is_array($v)) return $v;
  }
  if ($js = $r->get("hc:$name:last")) {
    $v = json_decode($js, true); if (is_array($v)) return $v;
  }
  return ['failing'=>false,'min'=>150];
}

function try_post(array $pick, string $payload): bool {
  $hc = $pick['name']==='default' ? 'default' : 'fallback';
  // Timeout dinâmico: minResponseTime + 40ms, cap 180ms
  $min = 150; // fallback caso não tenhamos saúde
  // (em produção poderíamos ler o valor real; aqui mantemos simples)
  $timeoutMs = min(180, $min + 40);

  [$code] = http_post_json($pick['url'].'/payments', $payload, $timeoutMs);
  return ($code>=200 && $code<300);
}

function finalize(Redis $r, string $cid, int $amountCents, string $proc, int $epoch): void {
  $member = $cid.'|'.$amountCents;
  $r->multi(Redis::MULTI)
    ->zAdd(KEY_Z_PREFIX.$proc, $epoch, $member)
    ->zRemRangeByScore(KEY_Z_PREFIX.$proc, 0, time()-172800)
    ->incr(KEY_CNT_PREFIX.$proc)
    ->incrBy(KEY_SUM_PREFIX.$proc, $amountCents)
    ->exec();
}

function http_post_json(string $url, string $payload, int $timeoutMs = 180): array {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT_MS => 80,
    CURLOPT_TIMEOUT_MS => $timeoutMs,
  ]);
  $resp = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  return [$code, $resp ?: null];
}