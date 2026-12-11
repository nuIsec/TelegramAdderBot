<?php

declare(strict_types=1);

use App\BotApplication;
use App\Config\Config;
use App\Config\EnvLoader;
use App\Database\Connection;
use App\Database\Crypto;
use App\Database\Migrator;
use App\Handlers\AdminFlowHandler;
use App\Handlers\UserFlowHandler;
use App\Localization\Translator;
use App\Mtproto\MadelineProtoBridge;
use App\Services\BackgroundJobService;
use App\Services\CsvExportService;
use App\Services\ForceSubscribeService;
use App\Services\SessionMonitorService;
use App\Storage\AccountRepository;
use App\Storage\BotStateRepository;
use App\Storage\UserLogRepository;
use App\Telegram\BotApiClient;

$baseDir = dirname(__DIR__);
$composerAutoload = $baseDir . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
if (is_file($composerAutoload)) {
    require_once $composerAutoload;
}

// Built-in PSR-4 fallback autoloader for App\* classes under bot/
spl_autoload_register(static function (string $class) use ($baseDir): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = $baseDir . DIRECTORY_SEPARATOR . 'bot' . DIRECTORY_SEPARATOR
        . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

EnvLoader::load($baseDir . DIRECTORY_SEPARATOR . '.env');

/**
 * Container builder returning all wired bot services backed by PDO SQL + encrypted sessions.
 *
 * @return array{
 *   config: Config,
 *   db: Connection,
 *   crypto: Crypto,
 *   api: BotApiClient,
 *   state: BotStateRepository,
 *   accounts: AccountRepository,
 *   logs: UserLogRepository,
 *   translator: Translator,
 *   mtproto: MadelineProtoBridge,
 *   forceSub: ForceSubscribeService,
 *   csvExport: CsvExportService,
 *   monitor: SessionMonitorService,
 *   jobs: BackgroundJobService,
 *   app: BotApplication
 * }
 */
function createBotContainer(string $baseDir): array
{
    $config = Config::fromEnv($baseDir);
    $db = new Connection($config);
    (new Migrator($db, $baseDir))->migrateIfNeeded();

    $crypto = new Crypto(
        $config->dbEncryptionKey,
        $config->botToken . '|' . $config->apiHash
    );
    $api = new BotApiClient($config->botToken);
    $state = new BotStateRepository($config, $db, $crypto);
    $accounts = new AccountRepository($config, $db, $crypto);
    $logs = new UserLogRepository($db, $crypto);
    $translator = new Translator();
    $mtproto = new MadelineProtoBridge($config, $accounts);
    $forceSub = new ForceSubscribeService($api, $state);
    $csvExport = new CsvExportService($config, $api);
    $monitor = new SessionMonitorService($config, $accounts, $state, $api, $translator, $mtproto, $logs);
    $jobs = new BackgroundJobService($config, $state, $api, $translator, $mtproto, $csvExport, $accounts, $monitor, $logs);
    $userFlow = new UserFlowHandler(
        $config,
        $api,
        $state,
        $accounts,
        $translator,
        $mtproto,
        $forceSub,
        $csvExport,
        $jobs,
        $monitor,
        $logs,
    );
    $adminFlow = new AdminFlowHandler(
        $config,
        $api,
        $state,
        $accounts,
        $translator,
        $forceSub,
    );
    $app = new BotApplication(
        $config,
        $api,
        $state,
        $translator,
        $forceSub,
        $userFlow,
        $adminFlow,
    );

    return [
        'config' => $config,
        'db' => $db,
        'crypto' => $crypto,
        'api' => $api,
        'state' => $state,
        'accounts' => $accounts,
        'logs' => $logs,
        'translator' => $translator,
        'mtproto' => $mtproto,
        'forceSub' => $forceSub,
        'csvExport' => $csvExport,
        'monitor' => $monitor,
        'jobs' => $jobs,
        'app' => $app,
    ];
}

return createBotContainer($baseDir);
