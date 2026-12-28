<?php

namespace app\service;

use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use think\facade\Cache;
use ZipArchive;

class UpdateService
{
    private const CACHE_KEY = 'mod_update_latest';
    private const CACHE_TTL = 1800;
    private const EMPTY_CACHE_TTL = 300;

    public function currentVersion(): string
    {
        return (string)config('app.version');
    }

    public function currentVersionText(): string
    {
        $upstream = trim((string)config('app.upstream_version'));
        $suffix = trim((string)config('app.mod_suffix'));
        if ($upstream !== '') {
            return $suffix !== '' ? $upstream . '-' . $suffix : $upstream;
        }
        return $this->currentVersion();
    }

    public function checkEnv(): array
    {
        $root = rtrim(app()->getRootPath(), '/\\');
        return [
            'ziparchive' => class_exists(ZipArchive::class),
            'writable' => is_dir($root) && is_writable($root),
            'root' => $root,
        ];
    }

    /**
     * 检查本仓库 GitHub Releases，而不是上游更新服务器。
     */
    public function checkUpdate(bool $force = false): array
    {
        $release = $this->latestRelease($force);
        $currentBuild = $this->currentVersion();
        $currentText = $this->currentVersionText();
        $tag = ltrim((string)($release['tag_name'] ?? ''), 'vV');

        if ($tag === '') {
            throw new Exception('更新仓库未返回版本号');
        }

        $downloadUrl = $this->findReleaseAsset($release);
        $newVersion = $this->isNewerVersion($tag, $currentText);
        if ($newVersion && $downloadUrl === '') {
            throw new Exception('发现新版本 ' . $tag . '，但 Release 中没有 zip 更新包');
        }

        return [
            'current_version' => $currentBuild,
            'current_version_text' => $currentText,
            'new_version' => $newVersion,
            'version_text' => $tag,
            'latest_version' => $this->parseLatestBuild((string)($release['body'] ?? '')),
            'download_url' => $downloadUrl,
            'download_url_mirror' => '',
            'release_url' => (string)($release['html_url'] ?? ''),
            'release_notes' => (string)($release['body'] ?? ''),
        ];
    }

    public function update(bool $useMirror = false): string
    {
        $env = $this->checkEnv();
        if (!$env['ziparchive']) {
            throw new Exception('当前PHP未安装ZipArchive扩展，无法在线更新');
        }
        if (!$env['writable']) {
            throw new Exception('网站根目录不可写，无法在线更新');
        }

        $info = $this->checkUpdate();
        if (!$info['new_version']) {
            throw new Exception('当前已是最新版本');
        }

        $url = $useMirror && $info['download_url_mirror'] !== '' ? $info['download_url_mirror'] : $info['download_url'];
        if (!preg_match('#^https?://#i', $url)) {
            throw new Exception('下载地址无效');
        }

        $zipFile = app()->getRuntimePath() . 'package.zip';
        if (is_file($zipFile)) {
            @unlink($zipFile);
        }

        try {
            $this->download($url, $zipFile);
            $this->extractZip($zipFile, $env['root']);
        } finally {
            if (is_file($zipFile)) {
                @unlink($zipFile);
            }
        }

        Cache::clear();
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        return $info['version_text'] !== '' ? $info['version_text'] : $this->currentVersionText();
    }

    private function latestRelease(bool $force = false): array
    {
        if (!$force) {
            $cached = Cache::get(self::CACHE_KEY);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $repo = trim((string)config('app.update_repository'));
        if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
            throw new Exception('更新仓库配置不正确');
        }

        $url = 'https://api.github.com/repos/' . $repo . '/releases/latest';
        try {
            $data = $this->requestJson($url);
        } catch (Exception $e) {
            if (str_contains($e->getMessage(), 'HTTP状态码：404')) {
                $empty = [
                    'tag_name' => 'v' . $this->currentVersionText(),
                    'body' => '',
                    'html_url' => 'https://github.com/' . $repo . '/releases',
                    'assets' => [],
                ];
                Cache::set(self::CACHE_KEY, $empty, self::EMPTY_CACHE_TTL);
                return $empty;
            }
            throw $e;
        }

        if (empty($data['tag_name'])) {
            throw new Exception('更新仓库返回数据异常');
        }
        Cache::set(self::CACHE_KEY, $data, self::CACHE_TTL);
        return $data;
    }

    /**
     * 版本格式：<上游语义版本>-mod<N>，例如 2.22.0-mod1。
     * 先比较上游版本，上游一致时再比较 mod 后缀数字。
     */
    private function isNewerVersion(string $latest, string $current): bool
    {
        [$latestUpstream, $latestMod] = $this->splitVersion($latest);
        [$currentUpstream, $currentMod] = $this->splitVersion($current);

        $cmp = version_compare($latestUpstream, $currentUpstream);
        if ($cmp !== 0) {
            return $cmp > 0;
        }
        return $this->compareModSuffix($latestMod, $currentMod) > 0;
    }

    private function splitVersion(string $version): array
    {
        $version = ltrim(trim($version), 'vV');
        if (preg_match('/^(.*?)-mod([A-Za-z0-9._-]*)$/i', $version, $matches)) {
            return [$matches[1], 'mod' . $matches[2]];
        }
        return [$version, ''];
    }

    private function compareModSuffix(string $latest, string $current): int
    {
        $latestNum = preg_match('/(\d+)/', $latest, $matches) ? (int)$matches[1] : null;
        $currentNum = preg_match('/(\d+)/', $current, $matches) ? (int)$matches[1] : null;

        if ($latestNum !== null && $currentNum !== null) {
            return $latestNum <=> $currentNum;
        }
        if ($latestNum !== null && $currentNum === null) {
            return 1;
        }
        if ($latestNum === null && $currentNum !== null) {
            return -1;
        }
        return strcmp($latest, $current) <=> 0;
    }

    private function findReleaseAsset(array $release): string
    {
        $assets = $release['assets'] ?? [];
        if (!is_array($assets)) {
            return '';
        }

        $fallback = '';
        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = (string)($asset['name'] ?? '');
            $url = (string)($asset['browser_download_url'] ?? '');
            if ($url === '' || !preg_match('/\.zip$/i', $name)) {
                continue;
            }
            if (str_contains(strtolower($name), 'dnsmgr-mod')) {
                return $url;
            }
            if ($fallback === '') {
                $fallback = $url;
            }
        }
        return $fallback;
    }

    private function parseLatestBuild(string $msg): string
    {
        $msg = strip_tags($msg);
        if (preg_match('/Build\s*(\d+)/i', $msg, $matches)) {
            return $matches[1];
        }
        if (preg_match('/\((\d{4,})\)/', $msg, $matches)) {
            return $matches[1];
        }
        return '';
    }

    private function requestJson(string $url): array
    {
        try {
            $options = $this->httpOptions(15, 10);
            $options['headers']['Accept'] = 'application/vnd.github+json';
            $options['headers']['X-GitHub-Api-Version'] = '2022-11-28';
            $client = new Client($options);
            $response = $client->request('GET', $url);
            $code = $response->getStatusCode();
            if ($code < 200 || $code >= 300) {
                throw new Exception('检测更新失败，HTTP状态码：' . $code);
            }
            $body = $response->getBody()->getContents();
        } catch (GuzzleException $e) {
            throw new Exception('检测更新失败：' . guzzle_error($e));
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new Exception('检测更新失败，更新仓库返回数据异常');
        }
        return $data;
    }

    private function download(string $url, string $savePath): void
    {
        try {
            $client = new Client($this->httpOptions(180, 20));
            $response = $client->request('GET', $url, ['sink' => $savePath]);
            $code = $response->getStatusCode();
            if ($code < 200 || $code >= 300) {
                throw new Exception('下载更新包失败，HTTP状态码：' . $code);
            }
        } catch (GuzzleException $e) {
            if (is_file($savePath)) {
                @unlink($savePath);
            }
            throw new Exception('下载更新包失败：' . guzzle_error($e));
        }

        if (!is_file($savePath) || filesize($savePath) < 100) {
            if (is_file($savePath)) {
                @unlink($savePath);
            }
            throw new Exception('下载更新包失败，文件为空');
        }

        $fh = fopen($savePath, 'rb');
        $magic = $fh ? fread($fh, 4) : '';
        if ($fh) {
            fclose($fh);
        }
        if ($magic !== "PK\x03\x04" && $magic !== "PK\x05\x06" && $magic !== "PK\x07\x08") {
            @unlink($savePath);
            throw new Exception('下载的文件不是有效的Zip安装包');
        }
    }

    private function extractZip(string $zipFile, string $dest): void
    {
        $zip = new ZipArchive();
        $open = $zip->open($zipFile);
        if ($open !== true) {
            throw new Exception('打开更新包失败（错误码：' . $open . '）');
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string)$zip->getNameIndex($i));
            if ($name === '' || str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name) || in_array('..', explode('/', $name), true)) {
                $zip->close();
                throw new Exception('更新包包含非法路径，已中止');
            }
        }

        $ok = $zip->extractTo($dest);
        $zip->close();
        if (!$ok) {
            throw new Exception('解压更新包失败');
        }
    }

    private function httpOptions(int $timeout, int $connectTimeout): array
    {
        $options = [
            'timeout' => $timeout,
            'connect_timeout' => $connectTimeout,
            'verify' => true,
            'http_errors' => false,
            'allow_redirects' => true,
            'headers' => [
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/137.0.0.0 Safari/537.36',
            ],
        ];
        $options['headers'] = normalize_http_headers($options['headers']);
        return $options;
    }
}
