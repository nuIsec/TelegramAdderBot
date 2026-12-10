<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Localization\Translator;
use App\Mtproto\MtprotoClientInterface;
use App\Storage\BotStateRepository;
use App\Telegram\BotApiClient;
use App\Telegram\InlineKeyboard;
use Throwable;

/**
 * Executes long-running MTProto extraction and member-addition jobs either
 * via detached CLI worker (`worker.php`) during webhook requests, or inline
 * when running inside CLI mode (`poll.php` / `worker.php`).
 */
final class BackgroundJobService
{
    public function __construct(
        private readonly Config $config,
        private readonly BotStateRepository $state,
        private readonly BotApiClient $api,
        private readonly Translator $translator,
        private readonly MtprotoClientInterface $mtproto,
        private readonly CsvExportService $csvExport,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public function dispatch(array $payload): void
    {
        $jobId = $this->state->createJob($payload);

        if (PHP_SAPI !== 'cli' && $this->canSpawnCliWorker()) {
            $workerScript = $this->config->baseDir . DIRECTORY_SEPARATOR . 'worker.php';
            $cmd = escapeshellarg($this->config->phpBinary)
                . ' ' . escapeshellarg($workerScript)
                . ' ' . escapeshellarg($jobId)
                . ' > /dev/null 2>&1 &';
            @exec($cmd);
            return;
        }

        $this->runJob($jobId);
    }

    public function runJob(string $jobId): void
    {
        $job = $this->state->getJob($jobId);
        if ($job === null) {
            return;
        }

        try {
            $type = (string) ($job['type'] ?? '');
            if ($type === 'extract') {
                $this->executeExtract($job);
            } elseif ($type === 'add_members') {
                $this->executeAddMembers($job);
            }
        } finally {
            $this->state->deleteJob($jobId);
        }
    }

    /** @param array<string, mixed> $job */
    private function executeExtract(array $job): void
    {
        $chatId = (int) $job['chat_id'];
        $lang = (string) ($job['lang'] ?? 'en');
        $sessionPath = (string) $job['session_path'];
        $target = (string) $job['target'];

        $sent = $this->api->sendMessage($chatId, InlineKeyboard::progressBar(0));
        $messageId = (int) ($sent['result']['message_id'] ?? 0);
        $lastPercent = 0;

        try {
            $members = $this->mtproto->extractMembers(
                $sessionPath,
                $target,
                function (int $percent) use ($chatId, $messageId, &$lastPercent): void {
                    $bucket = (int) (floor($percent / 10) * 10);
                    if ($bucket > $lastPercent && $messageId > 0) {
                        $lastPercent = $bucket;
                        $this->api->editMessageText($chatId, $messageId, InlineKeyboard::progressBar($bucket));
                    }
                }
            );

            if ($lastPercent < 100 && $messageId > 0) {
                $this->api->editMessageText($chatId, $messageId, InlineKeyboard::progressBar(100));
            }

            $count = count($members);
            $doneText = $this->translator->get('extract_done', $lang, ['count' => $count]);
            if ($messageId > 0) {
                $this->api->editMessageText(
                    $chatId,
                    $messageId,
                    InlineKeyboard::progressBar(100) . "\n\n" . $doneText
                );
            } else {
                $this->api->sendMessage($chatId, $doneText);
            }

            $caption = $this->translator->get('extract_csv_caption', $lang, ['count' => $count]);
            $this->csvExport->sendAndDestroyIdsCsv($chatId, $members, $caption);
        } catch (Throwable $e) {
            $errText = $this->translator->get('extract_failed', $lang, ['error' => $e->getMessage()]);
            if ($messageId > 0) {
                $this->api->editMessageText($chatId, $messageId, $errText);
            } else {
                $this->api->sendMessage($chatId, $errText);
            }
        }
    }

    /** @param array<string, mixed> $job */
    private function executeAddMembers(array $job): void
    {
        $chatId = (int) $job['chat_id'];
        $lang = (string) ($job['lang'] ?? 'en');
        $sessionPath = (string) $job['session_path'];
        $target = (string) $job['target'];
        $delay = max(0, (int) ($job['delay'] ?? 5));
        $memberRefs = is_array($job['members'] ?? null) ? $job['members'] : [];

        $initialText = $this->translator->get('add_members_running', $lang, [
            'target' => $target,
            'bar' => str_repeat('░', 10),
            'percent' => 0,
        ]);
        $sent = $this->api->sendMessage($chatId, $initialText);
        $messageId = (int) ($sent['result']['message_id'] ?? 0);
        $lastBucket = 0;

        try {
            $result = $this->mtproto->addMembers(
                $sessionPath,
                $target,
                $memberRefs,
                $delay,
                function (int $percent) use ($chatId, $messageId, $lang, $target, &$lastBucket): void {
                    $bucket = (int) (floor($percent / 10) * 10);
                    if ($bucket > $lastBucket && $messageId > 0) {
                        $lastBucket = $bucket;
                        $filled = (int) floor($bucket / 10);
                        $barOnly = str_repeat('█', $filled) . str_repeat('░', 10 - $filled);
                        $text = $this->translator->get('add_members_running', $lang, [
                            'target' => $target,
                            'bar' => $barOnly,
                            'percent' => $bucket,
                        ]);
                        $this->api->editMessageText($chatId, $messageId, $text);
                    }
                }
            );

            $doneText = $this->translator->get('add_members_finished', $lang, [
                'target' => $target,
                'added' => $result['added'],
                'failed' => $result['failed'],
            ]);

            if ($messageId > 0) {
                $this->api->editMessageText($chatId, $messageId, $doneText);
            } else {
                $this->api->sendMessage($chatId, $doneText);
            }
        } catch (Throwable $e) {
            $errText = $this->translator->get('add_members_failed', $lang, ['error' => $e->getMessage()]);
            if ($messageId > 0) {
                $this->api->editMessageText($chatId, $messageId, $errText);
            } else {
                $this->api->sendMessage($chatId, $errText);
            }
        }
    }

    private function canSpawnCliWorker(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }
        $disabled = (string) ini_get('disable_functions');
        return !str_contains($disabled, 'exec');
    }
}
