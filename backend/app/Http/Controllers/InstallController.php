<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Install\InstallException;
use App\Services\Install\InstallService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Web 安装向导：GET /install。
 *
 * 已安装（安装锁或管理员已存在）后所有入口直接 404，防止向导被重放。
 * 安装期间不依赖 session/cookie，接口统一豁免 CSRF（见 bootstrap/app.php）。
 *
 * 访问控制：**不要求部署令牌**，首次部署直接访问 /install 即可。
 * 安全性由三件事保证：
 * 1. 安装锁——装完立刻写 storage/app/install.lock，之后所有入口 404；
 * 2. 管理员兜底——锁文件被误删时，只要管理员表已有记录也判为已安装；
 * 3. 限流——index 30/分、requirements/test 10/分、run 4/分。
 *
 * 这意味着「谁先访问谁就能装」：与宝塔、Discuz 等国内同类面板一致。
 * 部署方应在装完后立刻确认 /install 已 404，而不是依赖令牌。
 */
class InstallController extends Controller
{
    public function __construct(
        private readonly InstallService $installer,
    ) {}

    public function index()
    {
        abort_if($this->installer->isInstalled(), 404);

        // 必须先于 view()：全新部署时视图缓存目录还不存在，
        // 直接渲染会抛「Please provide a valid cache path」。
        $this->installer->ensureRuntimeDirectories();

        return view('install.index');
    }

    public function requirements(): JsonResponse
    {
        abort_if($this->installer->isInstalled(), 404);

        return response()->json([
            'code' => 0,
            'data' => [
                'items' => $this->installer->requirements(),
                'passed' => $this->installer->requirementsPassed(),
            ],
        ]);
    }

    public function test(Request $request): JsonResponse
    {
        abort_if($this->installer->isInstalled(), 404);

        $database = $this->installer->testDatabase([
            'host' => (string) $request->input('db_host', ''),
            'port' => (int) $request->input('db_port', 3306),
            'database' => (string) $request->input('db_database', ''),
            'username' => (string) $request->input('db_username', ''),
            'password' => (string) $request->input('db_password', ''),
        ]);

        $redis = $this->installer->testRedis([
            'host' => (string) $request->input('redis_host', ''),
            'port' => (int) $request->input('redis_port', 6379),
            'password' => (string) $request->input('redis_password', ''),
        ]);

        // 失败时对外只返回固定文案，避免未认证探测端口的开放/拒绝差异；
        // 详细异常由 InstallService 内部以 debug 级别记录。
        return response()->json([
            'code' => 0,
            'data' => [
                'database' => $database['ok']
                    ? $database
                    : ['ok' => false, 'message' => '数据库连接失败，请检查配置', 'database_exists' => false, 'database_empty' => false],
                'redis' => $redis['ok']
                    ? $redis
                    : ['ok' => false, 'message' => 'Redis 连接失败，请检查配置'],
            ],
        ]);
    }

    public function run(Request $request): JsonResponse
    {
        abort_if($this->installer->isInstalled(), 404);

        try {
            $payload = $this->installer->validatePayload($request->all());
        } catch (InstallException $exception) {
            return $this->installError($exception->getMessage());
        }

        // 安装包含 schema 导入与迁移，放宽执行时限（FPM 层超时需运维侧放宽）。
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $logs = [];
        try {
            $result = $this->installer->install($payload, static function (string $message) use (&$logs): void {
                $logs[] = $message;
            });
        } catch (InstallException $exception) {
            return $this->installError($exception->getMessage(), $logs);
        } catch (Throwable $exception) {
            report($exception);

            return $this->installError('安装出现意外错误：'.$exception->getMessage(), $logs);
        }

        return response()->json([
            'code' => 0,
            'data' => [
                'logs' => $logs,
                'admin_username' => $result['admin_username'],
                'admin_email' => $result['admin_email'],
                'admin_url' => $payload['admin_url'],
            ],
        ]);
    }

    /**
     * @param  list<string>  $logs
     */
    private function installError(string $message, array $logs = []): JsonResponse
    {
        // 安装期依赖（DB/Redis/.env）未就绪，ApiResponseBuilder 可能不可用，故手写统一结构。
        return response()->json([
            'code' => 50000,
            'message' => $message,
            'data' => ['logs' => $logs],
        ], 422);
    }
}
