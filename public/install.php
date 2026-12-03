<?php
/**
 * 小罗斯监控 · 傻瓜式安装向导
 * 独立运行（PDO 直连数据库），不依赖框架。
 * 流程：环境检测 → 填数据库信息和管理员账号 → 一键建表写配置 → 进入网站
 * 已安装判断：runtime/install.lock 存在
 */
error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED);
ini_set('display_errors', '0');

define('ROOT', __DIR__ . '/..');
define('LOCK', ROOT . '/runtime/install.lock');
define('CONFIG', ROOT . '/config/database.php');

// 状态接口：登录页用这个判断未安装时自动跳转过来
if (isset($_GET['act']) && $_GET['act'] === 'status') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['installed' => is_file(LOCK)]);
    exit;
}

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function randKey() { return bin2hex(random_bytes(16)); }

$host = '127.0.0.1';
$port = '3306';
$dbname = '';
$dbuser = '';
$dbpass = '';
$adminUser = 'admin';
$adminPass = '';

$msg = '';        // 错误消息
$success = false; // 安装成功
$manualConfig = ''; // 配置文件无法自动写入时，给用户手动粘贴的内容

$installed = is_file(LOCK);

// ---------------- 处理安装提交 ----------------
if (!$installed && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $host      = trim($_POST['host'] ?? '');
    $port      = trim($_POST['port'] ?? '');
    $dbname    = trim($_POST['dbname'] ?? '');
    $dbuser    = trim($_POST['dbuser'] ?? '');
    $dbpass    = (string)($_POST['dbpass'] ?? '');
    $adminUser = trim($_POST['admin_user'] ?? '');
    $adminPass = (string)($_POST['admin_pass'] ?? '');

    if ($host === '')   $msg = '请填写数据库地址';
    elseif ($port === '' || !ctype_digit($port)) $msg = '数据库端口不正确（一般是 3306）';
    elseif ($dbname === '' || !preg_match('/^[A-Za-z0-9_\-]+$/', $dbname)) $msg = '数据库名不正确（只允许字母、数字、下划线）';
    elseif ($dbuser === '') $msg = '请填写数据库用户名';
    elseif ($adminUser === '') $msg = '请填写管理员账号';
    elseif (strlen($adminPass) < 6) $msg = '管理员密码至少 6 位';

    if ($msg === '') {
        try {
            $pdo = new PDO(
                "mysql:host={$host};port={$port};charset=utf8",
                $dbuser, $dbpass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 8]
            );
        } catch (Exception $e) {
            $msg = '数据库连接失败：请检查地址、端口、用户名和密码是否正确' . (strpos($e->getMessage(), 'Access denied') !== false ? '（用户名或密码错误）' : '');
        }
    }

    if ($msg === '') {
        // 数据库不存在就尝试创建（虚拟主机可能没权限，失败会提示手动创建）
        // $dbname 已通过正则校验（只含字母数字下划线），可直接拼接
        $dbExists = $pdo->query("SHOW DATABASES LIKE '" . $dbname . "'")->fetch();
        if (!$dbExists) {
            try {
                $pdo->exec("CREATE DATABASE `{$dbname}` DEFAULT CHARACTER SET utf8 COLLATE utf8_general_ci");
            } catch (Exception $e) {
                $msg = '数据库 ' . h($dbname) . ' 不存在且自动创建失败（虚拟主机/宝塔的数据库账号一般无权限自动建库）。请先到面板的「数据库」页面创建数据库，然后把这里的 数据库名/用户名/密码 换成面板给的值再点一键安装';
            }
        }
        if ($msg === '') {
            $pdo->exec("USE `{$dbname}`");
        }
    }

    if ($msg === '') {
        try {
            $hasSetting = $pdo->query("SHOW TABLES LIKE 'setting'")->fetch();
            if (!$hasSetting) {
                // 全新安装：建表 + 初始数据
                $pdo->exec("CREATE TABLE IF NOT EXISTS `pay_order` (
                    `id` bigint(20) NOT NULL AUTO_INCREMENT,
                    `close_date` bigint(20) NOT NULL DEFAULT 0,
                    `create_date` bigint(20) NOT NULL DEFAULT 0,
                    `is_auto` int(11) NOT NULL DEFAULT 0,
                    `notify_url` varchar(255) DEFAULT NULL,
                    `order_id` varchar(255) DEFAULT NULL,
                    `param` varchar(255) DEFAULT NULL,
                    `pay_date` bigint(20) NOT NULL DEFAULT 0,
                    `pay_id` varchar(255) DEFAULT NULL,
                    `pay_url` varchar(255) DEFAULT NULL,
                    `price` double NOT NULL DEFAULT 0,
                    `really_price` double NOT NULL DEFAULT 0,
                    `return_url` varchar(255) DEFAULT NULL,
                    `state` int(11) NOT NULL DEFAULT 0,
                    `type` int(11) NOT NULL DEFAULT 0,
                    PRIMARY KEY (`id`),
                    KEY `idx_pay_id` (`pay_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
                $pdo->exec("CREATE TABLE IF NOT EXISTS `pay_qrcode` (
                    `id` bigint(20) NOT NULL AUTO_INCREMENT,
                    `pay_url` varchar(255) DEFAULT NULL,
                    `price` double NOT NULL DEFAULT 0,
                    `type` int(11) NOT NULL DEFAULT 0,
                    PRIMARY KEY (`id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
                $pdo->exec("CREATE TABLE IF NOT EXISTS `setting` (
                    `vkey` varchar(255) NOT NULL,
                    `vvalue` varchar(255) DEFAULT NULL,
                    PRIMARY KEY (`vkey`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
                $pdo->exec("CREATE TABLE IF NOT EXISTS `tmp_price` (
                    `price` varchar(255) NOT NULL,
                    `oid` varchar(255) NOT NULL,
                    PRIMARY KEY (`price`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8");
            }

            // 初始配置（INSERT IGNORE 不覆盖已有值）
            $seed = $pdo->prepare("INSERT IGNORE INTO `setting` (`vkey`,`vvalue`) VALUES
                ('user','admin'),('pass','admin'),('notifyUrl',''),('returnUrl',''),
                ('key',''),('lastheart','0'),('lastpay','0'),('jkstate','-1'),
                ('close','5'),('payQf','1'),('wxpay',''),('zfbpay','')");
            $seed->execute();

            // 管理员账号密码
            $set = $pdo->prepare("UPDATE `setting` SET `vvalue`=? WHERE `vkey`=?");
            $set->execute([$adminUser, 'user']);
            $set->execute([$adminPass, 'pass']);

            // 通讯密钥：为空则自动生成
            $row = $pdo->query("SELECT `vvalue` FROM `setting` WHERE `vkey`='key'")->fetch(PDO::FETCH_ASSOC);
            $key = $row ? trim((string)$row['vvalue']) : '';
            $newKey = false;
            if ($key === '') {
                $key = randKey();
                $set->execute([$key, 'key']);
                $newKey = true;
            }

            // 写数据库配置文件
            $src = file_get_contents(CONFIG);
            $new = preg_replace("/'hostname'\s*=>\s*'[^']*'/", "'hostname'        => '" . addslashes($host) . "'", $src);
            $new = preg_replace("/'database'\s*=>\s*'[^']*'/", "'database'        => '" . addslashes($dbname) . "'", $new);
            $new = preg_replace("/'username'\s*=>\s*'[^']*'/", "'username'        => '" . addslashes($dbuser) . "'", $new);
            $new = preg_replace("/'password'\s*=>\s*'[^']*'/", "'password'        => '" . addslashes($dbpass) . "'", $new);
            $new = preg_replace("/'hostport'\s*=>\s*'[^']*'/", "'hostport'        => '{$port}'", $new);

            if ($new === null || !is_writable(dirname(CONFIG)) || file_put_contents(CONFIG, $new) === false) {
                // 自动写入失败：把配置内容给用户手动替换
                $manualConfig = $new !== null ? $new : $src;
            } else {
                // 写安装锁
                if (!is_dir(ROOT . '/runtime')) { @mkdir(ROOT . '/runtime', 0755, true); }
                @file_put_contents(LOCK, date('Y-m-d H:i:s'));
                $success = true;
            }
        } catch (Exception $e) {
            $msg = '安装出错：' . h($e->getMessage());
        }
    }
}

// ---------------- 环境检测 ----------------
$checks = [];
$checks[] = ['PHP 版本 >= 7.2（推荐 8.x）', version_compare(PHP_VERSION, '7.2.0', '>='), '当前 ' . PHP_VERSION];
$checks[] = ['PDO MySQL 扩展', extension_loaded('pdo_mysql'), '未开启 pdo_mysql 将无法安装'];
$checks[] = ['config 目录可写', is_writable(dirname(CONFIG)), '用于写入数据库配置'];
$checks[] = ['runtime 目录可写', is_writable(ROOT . '/runtime') || !is_dir(ROOT . '/runtime') && is_writable(ROOT), '用于写入安装锁'];
$envOk = true;
foreach ($checks as $c) { if (!$c[1]) { $envOk = false; } }

$siteUrl = (isset($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) === 'on' ? 'https://' : 'http://')
    . ($_SERVER['HTTP_HOST'] ?? '你的域名');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<title>小罗斯监控 · 安装向导</title>
<meta name="viewport" content="width=device-width, initial-scale=1, user-scalable=no">
<style>
:root{--blue:#2f6bff;--ink:#1c1c1e;--ink2:#5b5f66;--ink3:#8e8e93;--sep:rgba(60,60,67,.12);--ok:#34c759;--err:#ff3b30;
--font:-apple-system,BlinkMacSystemFont,"SF Pro SC","PingFang SC","Microsoft YaHei",sans-serif;}
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:var(--font);color:var(--ink);background:#eef1f8;min-height:100vh;padding:32px 16px;-webkit-font-smoothing:antialiased}
.wrap{max-width:520px;margin:0 auto}
.logo{text-align:center;margin-bottom:20px}
.logo .t{font-size:22px;font-weight:700}
.logo .s{font-size:13px;color:var(--ink3);margin-top:4px}
.card{background:#fff;border:1px solid var(--sep);border-radius:14px;padding:20px 22px;margin-bottom:14px}
.card h2{font-size:15px;margin-bottom:12px}
.env{list-style:none}
.env li{display:flex;align-items:center;gap:8px;padding:6px 0;font-size:13.5px;color:var(--ink2)}
.env .dot{width:8px;height:8px;border-radius:50%;flex:0 0 auto}
.env .ok{background:var(--ok)}.env .no{background:var(--err)}
.frow{margin-bottom:14px}
.frow label{display:block;font-size:13px;color:var(--ink2);margin-bottom:6px}
.frow input{width:100%;height:42px;border:1px solid var(--sep);border-radius:10px;padding:0 12px;font-size:15px;font-family:inherit;background:#fff;color:var(--ink);outline:none}
.frow input:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(47,107,255,.12)}
.grid2{display:grid;grid-template-columns:1fr 110px;gap:10px}
.tip{font-size:12px;color:var(--ink3);margin-top:5px}
.btn{width:100%;height:46px;border:none;border-radius:12px;background:var(--blue);color:#fff;font-size:16px;font-weight:600;font-family:inherit;cursor:pointer}
.btn:hover{filter:brightness(1.08)}
.err{background:rgba(255,59,48,.08);color:var(--err);border-radius:10px;padding:10px 14px;font-size:13.5px;margin-bottom:14px}
.succ{border:1px solid rgba(52,199,89,.35);background:rgba(52,199,89,.06);border-radius:14px;padding:20px 22px;margin-bottom:14px}
.succ .t{font-size:18px;font-weight:700;color:#1d8a3e;margin-bottom:12px}
.kv{display:flex;justify-content:space-between;gap:10px;padding:8px 0;border-top:1px solid var(--sep);font-size:13.5px}
.kv:first-of-type{border-top:none}
.kv .k{color:var(--ink2)}
.kv .v{font-family:ui-monospace,Menlo,Consolas,monospace;word-break:break-all;text-align:right}
.steps{list-style:none;counter-reset:s}
.steps li{position:relative;padding:7px 0 7px 30px;font-size:13.5px;color:var(--ink2);counter-increment:s}
.steps li::before{content:counter(s);position:absolute;left:0;top:7px;width:20px;height:20px;border-radius:50%;background:var(--blue);color:#fff;font-size:12px;display:flex;align-items:center;justify-content:center}
textarea{width:100%;height:180px;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:12px;border:1px solid var(--sep);border-radius:10px;padding:10px;color:var(--ink2)}
.a-btn{display:inline-block;height:44px;line-height:44px;padding:0 22px;border-radius:12px;background:var(--blue);color:#fff;text-decoration:none;font-size:15px;font-weight:600}
</style>
</head>
<body>
<div class="wrap">
    <div class="logo">
        <div class="t">小罗斯监控</div>
        <div class="s">安装向导 · 三步完成</div>
    </div>

<?php if ($installed): ?>
    <div class="succ">
        <div class="t">✓ 本系统已安装</div>
        <div class="kv"><span class="k">后台地址</span><span class="v"><?php echo h($siteUrl); ?>/</span></div>
        <div class="kv"><span class="k">安装时间</span><span class="v"><?php echo h(date('Y-m-d H:i:s', filemtime(LOCK))); ?></span></div>
        <p class="tip" style="margin-top:12px">如需重新安装，请删除服务器上 runtime 目录里的 install.lock 文件。</p>
    </div>
    <div class="card" style="text-align:center"><a class="a-btn" href="index.html">进入网站</a></div>

<?php elseif ($success): ?>
    <div class="succ">
        <div class="t">✓ 安装成功！</div>
        <div class="kv"><span class="k">网站后台</span><span class="v"><?php echo h($siteUrl); ?>/</span></div>
        <div class="kv"><span class="k">管理员账号</span><span class="v"><?php echo h($adminUser); ?></span></div>
        <div class="kv"><span class="k">通讯密钥</span><span class="v"><?php echo h($key); ?></span></div>
    </div>
    <div class="card">
        <h2>接下来做什么</h2>
        <ol class="steps">
            <li>点击下方按钮进入网站，用管理员账号登录</li>
            <li>后台「系统设置」→ 上传微信 / 支付宝收款码（注意：系统设置里上传<b>无金额</b>码，下方二维码处上传<b>带金额</b>码）</li>
            <li>手机安装监控 APK，填入服务端地址和通讯密钥，点开始监控（后台仪表盘显示在线即可）</li>
            <li>要接发卡/商城程序：支付渠道选「易支付」，网关填本站地址，密钥填上面的通讯密钥</li>
        </ol>
    </div>
    <div class="card" style="text-align:center"><a class="a-btn" href="index.html">进入网站</a></div>

<?php else: ?>

    <?php if ($manualConfig !== ''): ?>
        <div class="card">
            <h2 style="color:var(--err)">数据库已配置完成，但配置文件无法自动写入</h2>
            <p class="tip" style="margin-bottom:10px">请手动打开 <b>config/database.php</b>，把第 12 行开始的整个文件内容替换为下面这段，保存后刷新本页面：</p>
            <textarea readonly onclick="this.select()"><?php echo h($manualConfig); ?></textarea>
        </div>
    <?php endif; ?>

    <?php if ($msg): ?><div class="err">✕ <?php echo $msg; ?></div><?php endif; ?>

    <div class="card">
        <h2>① 环境检测</h2>
        <ul class="env">
            <?php foreach ($checks as $c): ?>
            <li><span class="dot <?php echo $c[1] ? 'ok' : 'no'; ?>"></span><?php echo h($c[0]); ?><?php if (isset($c[2]) && !$c[1]): ?>（<?php echo h($c[2]); ?>）<?php endif; ?></li>
            <?php endforeach; ?>
        </ul>
        <?php if (!$envOk): ?><p class="tip" style="margin-top:8px">存在未通过项，请先解决环境问题（一般宝塔面板在「软件商店 → PHP → 设置 → 扩展」里开启 pdo_mysql）。</p><?php endif; ?>
    </div>

    <?php if ($envOk): ?>
    <form method="post" autocomplete="off">
        <div class="card">
            <h2>② 数据库信息（面板创建数据库时给的）</h2>
            <div class="frow">
                <label>数据库地址</label>
                <div class="grid2">
                    <input name="host" value="<?php echo h($host); ?>" placeholder="一般 127.0.0.1 或 localhost">
                    <input name="port" value="<?php echo h($port); ?>" placeholder="端口">
                </div>
                <p class="tip">虚拟主机请填面板提供的数据库主机地址</p>
            </div>
            <div class="frow">
                <label>数据库名</label>
                <input name="dbname" value="<?php echo h($dbname); ?>" placeholder="请输入面板创建的数据库库名">
                <p class="tip">★ 先在面板「数据库」页面创建数据库再填这里！库名用面板生成的（常带前缀，如 xxx_vmq），不要自己起名</p>
            </div>
            <div class="frow">
                <label>数据库用户名</label>
                <input name="dbuser" value="<?php echo h($dbuser); ?>" placeholder="例如 root 或面板创建的用户">
            </div>
            <div class="frow">
                <label>数据库密码</label>
                <input name="dbpass" type="password" value="" placeholder="数据库密码">
            </div>
        </div>
        <div class="card">
            <h2>③ 管理员账号（登录后台用）</h2>
            <div class="frow">
                <label>管理员账号</label>
                <input name="admin_user" value="<?php echo h($adminUser); ?>" placeholder="默认 admin">
            </div>
            <div class="frow">
                <label>管理员密码</label>
                <input name="admin_pass" type="password" value="" placeholder="至少 6 位">
            </div>
            <p class="tip">通讯密钥会自动生成，装好后可在后台「系统设置」里查看。</p>
        </div>
        <button class="btn" type="submit">一键安装</button>
    </form>
    <?php endif; ?>
<?php endif; ?>
</div>
</body>
</html>
