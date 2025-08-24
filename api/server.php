<?php
declare(strict_types=1);

// API Swoole: POST /payments -> enfileira; GET /payments-summary -> auditoria

use Swoole\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;

const KEY_Q           = 'q:payments';
const KEY_CNT_PREFIX  = 'cnt:';          // cnt:default / cnt:fallback
const KEY_SUM_PREFIX  = 'sum_cents:';    // sum_cents:default / sum_cents:fallback
const KEY_Z_PREFIX    = 'z:';            // z:default / z:fallback
const RETAIN_SEC      = 172800;          // 48h

$redisHost = getenv('REDIS_HOST') ?: 'redis';
$redisPort = (int)(getenv('REDIS_PORT') ?: 6379);

$server = new Server('0.0.0.0', 9501, SWOOLE_BASE);
$server->set([
  'worker_num' => 1,
  'max_request' => 100000,
  'enable_coroutine' => true,
  'http_compression' => false,
]);

$server->on('start', function() {
  fwrite(STDERR, "[api] up on :9501\n");
});

$server->on('request', function (Request $req, Response $res) use ($redisHost,$redisPort) {
  static $r;
  if (!$r) {
    $r = new Redis();
    $r->connect($redisHost, $redisPort, 0.5);
    $r->setOption(Redis::OPT_READ_TIMEOUT, 0.3);
  }

  $path = parse_url($req->server['request_uri'] ?? '/', PHP_URL_PATH) ?: '/';
  $method = strtoupper($req->server['request_method'] ?? 'GET');

  // POST /payments  -> enfileira
  if ($method === 'POST' && $path === '/payments') {
    $raw = $req->rawContent() ?: '{}';
    $in = json_decode($raw, true);
    $cid = $in['correlationId'] ?? '';
    $amount = isset($in['amount']) ? (float)$in['amount'] : null;

    if (!is_string($cid) || !preg_match('/^[0-9a-fA-F-]{36}$/', $cid) || $amount === null || $amount <= 0) {
      return respond($res, 422, ['error' => 'invalid payload']);
    }

    // idempotência de recepção: se já visto, só ACK
    if (!$r->set("seen:$cid",'1',['nx','ex'=>3600])) {
      return respond($res, 202, ['message'=>'ok (queued)']);
    }

    $epoch = time();
    $msg = json_encode([
      'correlationId' => $cid,
      'amount'        => $amount,
      'requestedAt'   => gmdate('Y-m-d\TH:i:s.000\Z', $epoch),
      'epoch'         => $epoch
    ], JSON_UNESCAPED_SLASHES);

    // LPush para throughput; workers consumirão via BRPOP
    $r->lPush(KEY_Q, $msg);
    return respond($res, 202, ['message'=>'ok (queued)']);
  }

  // GET /payments-summary[?from=...&to=...]
  if ($method === 'GET' && $path === '/payments-summary') {
    $from = $req->get['from'] ?? null;
    $to   = $req->get['to']   ?? null;

    $procs = ['default','fallback'];

    // sem janela: O(1) via contadores acumulados
    if ($from === null && $to === null) {
      $out = [];
      foreach ($procs as $p) {
        $cnt  = (int)($r->get(KEY_CNT_PREFIX.$p) ?: 0);
        $sumC = (int)($r->get(KEY_SUM_PREFIX.$p) ?: 0);
        $out[$p] = ['totalRequests'=>$cnt, 'totalAmount'=>$sumC / 100.0];
      }
      return respond($res, 200, $out);
    }

    // com janela: zset por score (epoch seg)
    $min = $from ? strtotime($from) : '-inf';
    $max = $to   ? strtotime($to)   : '+inf'; // se preferir 'to' exclusivo: strtotime($to) - 1

    $out = [];
    foreach ($procs as $p) {
      $members = $r->zRangeByScore(KEY_Z_PREFIX.$p, $min, $max);
      $cnt = count($members);
      $sumC = 0;
      foreach ($members as $m) {
        $pos = strpos($m, '|');
        if ($pos !== false) $sumC += (int)substr($m, $pos+1);
      }
      $out[$p] = ['totalRequests'=>$cnt, 'totalAmount'=>$sumC / 100.0];
    }
    return respond($res, 200, $out);
  }

  // fallback
  return respond($res, 404, ['error'=>'not found']);
});

function respond(Response $res, int $code, array $data): void {
  $res->status($code);
  $res->header('Content-Type','application/json; charset=utf-8');
  $res->end($data ? json_encode($data, JSON_UNESCAPED_SLASHES) : '');
}

$server->start();