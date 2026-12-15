<?php
// 在 Linux 上运行：php tests/controller.php（PHP >= 7.4，无需 root）。
use DirectAdmin\RedisManagement\Controllers\RedisController;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

function check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function removeFixture($path)
{
    if (is_dir($path) && !is_link($path)) {
        foreach (new FilesystemIterator($path) as $entry) {
            removeFixture($entry->getPathname());
        }
        check(rmdir($path), '无法清理测试目录：' . $path);
    } else {
        check(unlink($path), '无法清理测试文件：' . $path);
    }
}

function checkMode($path, $mode)
{
    clearstatcache(true, $path);
    check(is_file($path) && (fileperms($path) & 0777) === $mode,
        sprintf('%s 不存在或权限不是 %04o', basename($path), $mode));
}

function runRegression($root)
{
    foreach (['php/Controllers/RedisController.php', 'php/Config/main.php', 'php/Templates/redis-instance.conf'] as $file) {
        check(mkdir(dirname($root . '/' . $file), 0700, true), '创建插件副本目录失败');
        check(copy(dirname(__DIR__) . '/' . $file, $root . '/' . $file), '复制失败：' . $file);
    }
    $configDir = $root . '/conf';
    $dataDir = $root . '/redis-data';
    $config = [
        'redis' => ['user' => null, 'group' => null, 'configDir' => $configDir, 'dataDir' => $dataDir],
        'plugin' => ['dataUser' => null, 'dataGroup' => null, 'dataFile' => 'data/instances.json', 'startPort' => 17001],
    ];
    check(file_put_contents($root . '/php/Config/local.php', '<?php return ' . var_export($config, true) . ';') !== false,
        '写入临时插件配置失败');
    require $root . '/php/Controllers/RedisController.php';

    class TestController extends RedisController
    {
        public $calls = [];
        public $failStart = false;

        public function _enableService($port) { $this->calls['enable'][] = (int) $port; return true; }
        public function _startService($port) { $this->calls['start'][] = (int) $port; return !$this->failStart; }
        public function _stopService($port) { $this->calls['stop'][] = (int) $port; return true; }
        public function _disableService($port) { $this->calls['disable'][] = (int) $port; return true; }
    }

    // 两个写入者先读同一个空索引；第二个写入后，第一个继续使用旧对象删除。
    $first = new TestController();
    $second = new TestController();
    check($first->createInstance('alice'), 'alice 创建失败');
    check($second->createInstance('bob'), 'bob 创建失败');
    $reader = new TestController();
    $alice = $reader->getInstances('alice');
    $bob = $reader->getInstances('bob');
    check(is_array($alice) && count($alice) === 1 && is_array($bob) && count($bob) === 1,
        '旧快照交错写入丢失了实例，或用户查询未隔离');
    $a = array_key_first($alice);
    $b = array_key_first($bob);
    check($a !== $b && $alice[$a]['username'] === 'alice' && $bob[$b]['username'] === 'bob', '端口或归属错误');
    $all = $reader->getAllInstances();
    check(count($all) === 2 && $all['alice'] === $alice && $all['bob'] === $bob, '管理查询不完整');
    check(!$reader->getInstances('nobody') && !$reader->getInstances(''), '空用户或未知用户看到了实例');
    checkMode($root . '/data/instances.json', 0600);
    checkMode("$configDir/$a.conf", 0640);
    checkMode("$configDir/$b.conf", 0640);
    check($reader->deleteInstance('alice', $b) === false && !$reader->calls, '跨用户删除未被无副作用地拒绝');
    check($first->deleteInstance('alice', $a), '删除自己的实例失败');
    $reader = new TestController();
    check(!$reader->getInstances('alice') && $reader->getInstances('bob') === $bob, '旧快照删除破坏了其他用户的索引');
    check(!file_exists("$configDir/$a.conf") && !file_exists("$dataDir/$a") && is_dir("$dataDir/$b"), '删除后的实例文件不正确');
    checkMode("$configDir/$b.conf", 0640);

    $reader->failStart = true;
    check($reader->createInstance('bob') === false, '启动失败却报告创建成功');
    $failed = $reader->calls['start'][0] ?? null;
    check($failed !== null && $reader->calls['enable'] === [$failed] && $reader->calls['disable'] === [$failed]
        && $reader->calls['stop'] === [$failed], '启动失败未撤销服务操作');
    check(!file_exists("$configDir/$failed.conf") && !file_exists("$dataDir/$failed"), '启动失败遗留了实例文件');
    check((new TestController())->getAllInstances() === ['bob' => $bob], '启动失败改变了已持久化的实例');

    $indexPath = $root . '/data/instances.json';
    $index = json_decode(file_get_contents($indexPath), true);
    check($index['nextInstancePort'] === $b + 1, '删除非尾端实例不应回退到中间空位');
    $index['nextInstancePort'] = $failed + 1;
    check(file_put_contents($indexPath, json_encode($index)) !== false, '写入旧版索引失败');
    $writer = new TestController();
    check($writer->createInstance('carol') && isset($writer->getInstances('carol')[$failed]), '旧索引跳过了可用尾端端口');
    check($writer->deleteInstance('carol', $failed), '删除尾端实例失败');
    check(json_decode(file_get_contents($indexPath), true)['nextInstancePort'] === $b + 1, '尾端删除后索引未回退');
    check($writer->deleteAllUserInstances('bob'), '清空最后一个账户失败');
    check(json_decode(file_get_contents($indexPath), true)['nextInstancePort'] === $config['plugin']['startPort'], '清空后没有恢复起始端口');

    $port = (string) $b;
    $token = $reader->getActionToken('bob', 'delete', $port);
    $keyPath = $root . '/data/.form-key';
    checkMode($keyPath, 0600);
    check(filesize($keyPath) === 32, '表单密钥必须是 32 个原始字节');
    $verifier = new TestController();
    check(is_string($token) && $token !== '' && $verifier->isValidActionToken('bob', 'delete', $port, $token) === true,
        '新控制器未能验证合法 token');
    $create = $reader->getActionToken('bob', 'create', '');
    check($verifier->isValidActionToken('bob', 'create', '', $create) === true, '合法创建 token 被拒绝');
    $altered = ($token[0] === '0' ? '1' : '0') . substr($token, 1);
    foreach ([['alice', 'delete', $port, $token], ['bob', 'create', $port, $token],
              ['bob', 'delete', (string) $a, $token], ['bob', 'delete', $port, $altered], ['bob', 'delete', $port, '']] as $args) {
        check($verifier->isValidActionToken(...$args) === false, '错误的身份、动作、端口或 token 未被拒绝');
    }
    check(file_put_contents($keyPath, random_bytes(32)) === 32, '替换临时密钥失败');
    check((new TestController())->isValidActionToken('bob', 'delete', $port, $token) === false, '更换密钥后旧 token 仍有效');
}

try {
    check(PHP_OS_FAMILY === 'Linux' && PHP_VERSION_ID >= 70400, '需要 Linux 和 PHP CLI >= 7.4');
    $tmp = realpath(sys_get_temp_dir());
    $source = dirname(__DIR__) . '/';
    check($tmp !== false && strpos($tmp . '/', $source) !== 0, '请设置 TMPDIR 为源码目录以外的可写目录');
    $root = $tmp . '/redis-controller-' . bin2hex(random_bytes(12));
    check(mkdir($root, 0700), '创建临时测试目录失败');
    try {
        runRegression($root);
    } finally {
        removeFixture($root);
    }
    echo "OK: controller 回归测试通过\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
