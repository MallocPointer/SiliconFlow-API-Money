<?php
function h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function mask_key($key) {
    $key = trim($key);
    $len = strlen($key);
    if ($len <= 12) return h($key);
    return h(substr($key, 0, 4) . '...' . substr($key, -4));
}

function http_get_json_with_bearer($url, $apiKey) {
    $headers = [
        'Authorization: Bearer ' . trim($apiKey),
        'Accept: application/json',
        'Content-Type: application/json',
        'User-Agent: Mozilla/5.0 money.airymoon.com PHP Balance Checker'
    ];

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_ENCODING => ''
    ]);

    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);

    if ($errno !== 0) {
        return [
            'ok' => false,
            'stage' => 'curl',
            'error' => 'cURL错误: ' . $error,
            'http_code' => $httpCode,
            'content_type' => $contentType,
            'raw' => $body
        ];
    }

    $json = json_decode($body, true);
    if (!is_array($json)) {
        return [
            'ok' => false,
            'stage' => 'json',
            'error' => '返回非 JSON',
            'http_code' => $httpCode,
            'content_type' => $contentType,
            'raw' => $body
        ];
    }

    return [
        'ok' => true,
        'http_code' => $httpCode,
        'content_type' => $contentType,
        'json' => $json
    ];
}

function sf_query_user_info($apiKey) {
    $apiKey = trim($apiKey);
    if ($apiKey === '') {
        return ['ok' => false, 'error' => '空 Key'];
    }

    $endpoints = [
        'https://api.siliconflow.com/v1/user/info',
        'https://api.siliconflow.cn/v1/user/info'
    ];

    $last = null;
    foreach ($endpoints as $endpoint) {
        $ret = http_get_json_with_bearer($endpoint, $apiKey);
        $ret['endpoint'] = $endpoint;
        $last = $ret;

        if (!$ret['ok']) {
            continue;
        }

        $json = $ret['json'];
        if ((int)$ret['http_code'] !== 200) {
            $msg = isset($json['message']) ? (string)$json['message'] : ('HTTP ' . $ret['http_code']);
            $last = ['ok' => false, 'error' => $msg, 'endpoint' => $endpoint, 'raw' => $json];
            continue;
        }

        if (!isset($json['data']) || !is_array($json['data'])) {
            $last = ['ok' => false, 'error' => '缺少 data 字段', 'endpoint' => $endpoint, 'raw' => $json];
            continue;
        }

        $data = $json['data'];
        return [
            'ok' => true,
            'endpoint' => $endpoint,
            'balance' => isset($data['balance']) ? (string)$data['balance'] : '0',
            'totalBalance' => isset($data['totalBalance']) ? (string)$data['totalBalance'] : '',
            'chargeBalance' => isset($data['chargeBalance']) ? (string)$data['chargeBalance'] : '',
            'id' => isset($data['id']) ? (string)$data['id'] : '',
            'name' => isset($data['name']) ? (string)$data['name'] : '',
            'email' => isset($data['email']) ? (string)$data['email'] : '',
            'status' => isset($data['status']) ? (string)$data['status'] : ''
        ];
    }

    if (is_array($last) && isset($last['error']) && $last['error'] === '返回非 JSON') {
        $snippet = '';
        if (isset($last['raw']) && is_string($last['raw'])) {
            $snippet = trim(substr(strip_tags($last['raw']), 0, 120));
        }
        return [
            'ok' => false,
            'error' => '返回非 JSON' . ($snippet !== '' ? '：' . $snippet : ''),
            'endpoint' => isset($last['endpoint']) ? $last['endpoint'] : ''
        ];
    }

    return [
        'ok' => false,
        'error' => is_array($last) && isset($last['error']) ? $last['error'] : '请求失败',
        'endpoint' => is_array($last) && isset($last['endpoint']) ? $last['endpoint'] : ''
    ];
}

$input = '';
$results = [];
$totalAmount = 0.0;
$countHasBalance = 0;
$countZero = 0;
$countInvalid = 0;
$countTotal = 0;
$serverMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = isset($_POST['api_keys']) ? trim((string)$_POST['api_keys']) : '';
    if ($input === '') {
        $serverMessage = '请输入 API Key。';
    } else {
        $parts = preg_split('/[\r\n,]+/', $input);
        $keys = [];
        foreach ($parts as $part) {
            $k = trim($part);
            if ($k !== '') $keys[] = $k;
        }
        $keys = array_values(array_unique($keys));

        foreach ($keys as $idx => $key) {
            $countTotal++;
            $ret = sf_query_user_info($key);

            if ($ret['ok']) {
                $balance = (float)$ret['balance'];
                $totalAmount += $balance;
                if ($balance > 0) {
                    $countHasBalance++;
                    $state = '有效 / 有余额';
                    $stateClass = 'ok';
                } else {
                    $countZero++;
                    $state = '有效 / 无余额';
                    $stateClass = 'zero';
                }

                $userInfo = 'ID: ' . ($ret['id'] !== '' ? h($ret['id']) : '-') .
                            '<br>邮箱: ' . ($ret['email'] !== '' ? h($ret['email']) : '-') .
                            '<br>接口: ' . h($ret['endpoint']);

                $results[] = [
                    'no' => $idx + 1,
                    'masked_key' => mask_key($key),
                    'state' => $state,
                    'state_class' => $stateClass,
                    'balance' => number_format($balance, 4, '.', ''),
                    'info' => '查询成功',
                    'user' => $userInfo,
                    'copy' => $key
                ];
            } else {
                $countInvalid++;
                $results[] = [
                    'no' => $idx + 1,
                    'masked_key' => mask_key($key),
                    'state' => '无效',
                    'state_class' => 'invalid',
                    'balance' => '-',
                    'info' => h($ret['error']) . (isset($ret['endpoint']) && $ret['endpoint'] !== '' ? '<br>接口: ' . h($ret['endpoint']) : ''),
                    'user' => '-',
                    'copy' => $key
                ];
            }
        }

        $serverMessage = '已完成查询。以下是API金额信息详情';
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>硅基流动 API 余额查询</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:linear-gradient(180deg,#07142b 0%,#08101e 100%);color:#eaf2ff;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",Arial,sans-serif}
.wrap{max-width:1200px;margin:34px auto;padding:0 18px}
.panel{background:rgba(24,36,57,.96);border:1px solid rgba(255,255,255,.08);border-radius:18px;padding:28px;box-shadow:0 12px 40px rgba(0,0,0,.28)}
h1{margin:0 0 26px;text-align:center;font-size:34px;line-height:1.2;font-weight:800}
.notice{display:flex;gap:12px;align-items:flex-start;background:#20385a;border-left:4px solid #3b82f6;padding:18px;border-radius:12px;color:#cfe2ff;margin-bottom:28px}
.notice .icon{width:22px;height:22px;border-radius:50%;border:2px solid #60a5fa;color:#60a5fa;display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:700;flex:0 0 22px;margin-top:2px}
.label{font-size:17px;font-weight:700;margin:0 0 12px}
textarea{width:100%;min-height:180px;resize:vertical;border-radius:14px;border:1px solid rgba(255,255,255,.12);background:#071225;color:#f7fbff;padding:18px;font-size:15px;line-height:1.65;outline:none}
textarea:focus{border-color:#4f8cff;box-shadow:0 0 0 3px rgba(79,140,255,.15)}
.submit-wrap{margin-top:20px}
button{width:100%;border:none;border-radius:14px;background:#4b86f7;color:#fff;padding:18px 20px;font-size:16px;font-weight:800;cursor:pointer}
button:hover{background:#5a93ff}
.msg{margin-top:14px;color:#b8c8dd;font-size:14px}
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-top:30px}
.card{border-radius:16px;padding:22px 18px;text-align:center;border:1px solid rgba(255,255,255,.12);background:#1c2a41}
.card .num{font-size:34px;font-weight:800;line-height:1.1;margin-bottom:8px}
.card.blue{border-color:#3678ff;color:#5e98ff}
.card.green{border-color:#1fd39d;color:#21d69f}
.card.yellow{border-color:#f6aa1a;color:#ffb01f}
.card.red{border-color:#eb4b5a;color:#ff5c6a}
.table-wrap{margin-top:24px;overflow:auto;border-radius:14px;border:1px solid rgba(255,255,255,.08);background:#18253b}
table{width:100%;border-collapse:collapse;min-width:980px}
th,td{padding:16px 14px;border-bottom:1px solid rgba(255,255,255,.06);text-align:left;font-size:15px;vertical-align:top}
th{background:#324158;color:#dfe9fb;font-weight:800}
tr:hover td{background:rgba(255,255,255,.02)}
.state.ok{color:#19d69c;font-weight:800}
.state.zero{color:#ffb120;font-weight:800}
.state.invalid{color:#ff5b67;font-weight:800}
.copy-box{display:inline-block;padding:8px 12px;border-radius:8px;background:#202d42;border:1px solid rgba(255,255,255,.08);color:#dbe8fb;font-size:13px;word-break:break-all}
.footer-tip{margin-top:18px;color:#97aac6;font-size:13px}
@media (max-width:900px){.stats{grid-template-columns:repeat(2,1fr)}h1{font-size:28px}}
@media (max-width:560px){.wrap{padding:0 12px}.panel{padding:18px}.stats{grid-template-columns:1fr}h1{font-size:24px}}
</style>
</head>
<body>
<div class="wrap">
    <div class="panel">
        <h1>硅基流动 API 余额查询</h1>

        <div class="notice">
            <div class="icon">i</div>
            <div>
                <div style="font-weight:800;margin-bottom:6px;">Tips：</div>
                <div>若一次性查询多个密钥，所需时间较长，请耐心等待，本页面不含任何储存，可方放心使用，开源仓库：https://github.com/MallocPointer/SiliconFlow-API-Money
		</div>
            </div>
        </div>

        <form method="post" action="">
            <div class="label">API Key（可批量，一行一个或逗号分隔）</div>
            <textarea name="api_keys" placeholder="支持两种输入方式：&#10;1. 一行一个 API Key"><?php echo h($input); ?></textarea>
            <div class="submit-wrap">
                <button type="submit">批量查询余额</button>
            </div>
        </form>

        <?php if ($serverMessage !== ''): ?>
            <div class="msg"><?php echo h($serverMessage); ?></div>
        <?php endif; ?>

        <?php if ($countTotal > 0): ?>
        <div class="stats">
            <div class="card blue"><div class="num"><?php echo number_format($totalAmount, 4, '.', ''); ?></div><div>总余额（元）</div></div>
            <div class="card green"><div class="num"><?php echo $countHasBalance; ?></div><div>有余额</div></div>
            <div class="card yellow"><div class="num"><?php echo $countZero; ?></div><div>无余额</div></div>
            <div class="card red"><div class="num"><?php echo $countInvalid; ?></div><div>无效</div></div>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>API Key</th>
                        <th>状态</th>
                        <th>余额（元）</th>
                        <th>返回信息</th>
                        <th>用户信息</th>
                        <th>原始 Key</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($results as $row): ?>
                    <tr>
                        <td><?php echo (int)$row['no']; ?></td>
                        <td><?php echo $row['masked_key']; ?></td>
                        <td><span class="state <?php echo h($row['state_class']); ?>"><?php echo h($row['state']); ?></span></td>
                        <td><?php echo h($row['balance']); ?></td>
                        <td><?php echo $row['info']; ?></td>
                        <td><?php echo $row['user']; ?></td>
                        <td><span class="copy-box"><?php echo h($row['copy']); ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="footer-tip">所得信息接口是 <code>GET https://api.siliconflow.com/v1/user/info</code>，Bearer 鉴权，返回字段包含 <code>data.balance</code>。citeturn786517search0turn786517search2</div>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
