<?php

/**
 * 版本比较回归测试。
 *
 * 版本格式：<上游语义版本>-mod<N>，例如 2.22.0-mod1。
 */

require __DIR__ . '/../vendor/autoload.php';

$service = new \app\service\UpdateService();
$method = new ReflectionMethod($service, 'isNewerVersion');
$method->setAccessible(true);

$cases = [
    ['2.22.0-mod2', '2.22.0-mod1', true],
    ['2.22.0-mod10', '2.22.0-mod2', true],
    ['2.23.0-mod0', '2.22.0-mod1', true],
    ['3.0.0-mod1', '2.22.0-mod99', true],
    ['2.22.0-mod1', '2.22.0-mod1', false],
    ['2.21.0-mod9', '2.22.0-mod1', false],
    ['2.22.0', '2.22.0-mod1', false],
];

foreach ($cases as [$latest, $current, $expected]) {
    $actual = $method->invoke($service, $latest, $current);
    if ($actual !== $expected) {
        throw new RuntimeException(sprintf(
            '版本比较失败：latest=%s current=%s expected=%s actual=%s',
            $latest,
            $current,
            $expected ? 'true' : 'false',
            $actual ? 'true' : 'false'
        ));
    }
    echo $latest . ' > ' . $current . ' => ' . ($actual ? 'true' : 'false') . "\n";
}

echo "Update version comparison OK\n";
