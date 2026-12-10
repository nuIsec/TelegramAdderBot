<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Localization\Translator;
use App\Mtproto\MtprotoClientInterface;
use App\Storage\AccountRepository;
use App\Storage\BotStateRepository;
use App\Telegram\BotApiClient;
use App\Telegram\InlineKeyboard;
use Throwable;

/**
 * Scans registered MTProto account sessions on demand ("Verify" / "Scan All")
 * and runs 30-second periodic verification checks, alerting the Telegram user
 * immediately if an account's session has been logged out or revoked.
 */
final class SessionMonitorService
{
    public const CHECK_INTERVAL_SECONDS = 30;

    public function __construct(
        private readonly Config $config,
        private readonly AccountRepository $accounts,
        private readonly BotStateRepository $state,
        private readonly BotApiClient $api,
        private readonly Translator $translator,
        private readonly MtprotoClientInterface $mtproto,
    ) {
    }

    /**
     * Verifies a single registered account session live against Telegram MTProto.
     *
     * @return array{
     *   phone: string,
     *   status: string,
     *   label: string,
     *   username: ?string,
     *   checked_at: int,
     *   notified: bool,
     *   error: ?string
     * }
     */
    public function verifyAccount(
        int $userId,
        string $phone,
        ?string $lang = null,
        bool $notifyOnLogout = true
    ): array {
        $phone = AccountRepository::sanitizePhone($phone);
        $now = time();

        if (!$this->config->hasMtprotoCredentials() || !$this->mtproto->isAvailable()) {
            return [
                'phone' => $phone,
                'status' => 'error',
                'label' => $phone,
                'username' => null,
                'checked_at' => $now,
                'notified' => false,
                'error' => $this->translator->get(
                    !$this->config->hasMtprotoCredentials() ? 'mtproto_missing_credentials' : 'mtproto_missing_library',
                    $lang ?? $this->state->getUserLanguage($userId)
                ),
            ];
        }

        $prevAccount = $this->accounts->getAccount($userId, $phone);
        $prevStatus = (string) ($prevAccount['status'] ?? 'active');
        $sessionPath = $this->accounts->sessionPath($userId, $phone);

        try {
            $res = $this->mtproto->checkSession($sessionPath);

            if (!empty($res['authorized'])) {
                $label = (string) ($res['label'] ?? $phone);
                $username = isset($res['username']) && $res['username'] !== '' ? (string) $res['username'] : null;

                $this->accounts->updateAccountSessionStatus(
                    $userId,
                    $phone,
                    'active',
                    false,
                    $now,
                    $label,
                    $username
                );

                return [
                    'phone' => $phone,
                    'status' => 'active',
                    'label' => $label !== '' ? $label : $phone,
                    'username' => $username,
                    'checked_at' => $now,
                    'notified' => false,
                    'error' => null,
                ];
            }

            $notified = $this->markLoggedOutAndMaybeNotify($userId, $phone, $lang, $notifyOnLogout, $now);

            return [
                'phone' => $phone,
                'status' => 'logged_out',
                'label' => $phone,
                'username' => null,
                'checked_at' => $now,
                'notified' => $notified,
                'error' => null,
            ];
        } catch (Throwable $e) {
            if ($this->isLoggedOutException($e)) {
                $notified = $this->markLoggedOutAndMaybeNotify($userId, $phone, $lang, $notifyOnLogout, $now);

                return [
                    'phone' => $phone,
                    'status' => 'logged_out',
                    'label' => $phone,
                    'username' => null,
                    'checked_at' => $now,
                    'notified' => $notified,
                    'error' => null,
                ];
            }

            $sanitizedError = ErrorSanitizer::forUser($e, 'session_verify');
            $this->accounts->updateAccountSessionStatus($userId, $phone, 'disconnected', false, $now);

            $notifiedDisconnected = false;
            if ($notifyOnLogout && $prevStatus !== 'disconnected' && $prevStatus !== 'logged_out') {
                $this->sendDisconnectedNotification($userId, $phone, $sanitizedError, $lang);
                $notifiedDisconnected = true;
            }

            return [
                'phone' => $phone,
                'status' => 'disconnected',
                'label' => $phone,
                'username' => null,
                'checked_at' => $now,
                'notified' => $notifiedDisconnected,
                'error' => $sanitizedError,
            ];
        }
    }

    /**
     * Scans all registered accounts for a specific user immediately.
     *
     * @return array<int, array{
     *   phone: string,
     *   status: string,
     *   label: string,
     *   username: ?string,
     *   checked_at: int,
     *   notified: bool,
     *   error: ?string
     * }>
     */
    public function scanUserAccounts(int $userId, ?string $lang = null, bool $notifyOnLogout = true): array
    {
        $saved = $this->accounts->listAccounts($userId);
        $resolvedLang = $lang ?? $this->state->getUserLanguage($userId);
        $results = [];

        foreach ($saved as $account) {
            $phone = (string) ($account['phone'] ?? '');
            if ($phone === '') {
                continue;
            }
            $results[] = $this->verifyAccount($userId, $phone, $resolvedLang, $notifyOnLogout);
        }

        return $results;
    }

    /**
     * Checks all monitored accounts whose last verification is older than $intervalSeconds (default 30s).
     * Atomically claims each check window so parallel poll/monitor/worker processes never double-check or spam alerts.
     */
    public function tickDueChecks(int $intervalSeconds = self::CHECK_INTERVAL_SECONDS, ?int $onlyUserId = null): int
    {
        if (!$this->config->hasMtprotoCredentials() || !$this->mtproto->isAvailable()) {
            return 0;
        }

        $dueAccounts = $this->accounts->listDueAccounts($intervalSeconds, $onlyUserId);
        $checked = 0;

        foreach ($dueAccounts as $entry) {
            $uid = (int) $entry['user_id'];
            $phone = (string) $entry['phone'];
            if (!$this->accounts->claimAccountCheck($uid, $phone, $intervalSeconds)) {
                continue;
            }

            $this->verifyAccount($uid, $phone, null, true);
            $checked++;
        }

        return $checked;
    }

    private function markLoggedOutAndMaybeNotify(
        int $userId,
        string $phone,
        ?string $lang,
        bool $notifyOnLogout,
        int $checkedAt
    ): bool {
        if ($notifyOnLogout) {
            $shouldSend = $this->accounts->claimLogoutNotification($userId, $phone, $checkedAt);
            if ($shouldSend) {
                $this->sendLogoutNotification($userId, $phone, $lang);
                return true;
            }
            return false;
        }

        $this->accounts->updateAccountSessionStatus($userId, $phone, 'logged_out', false, $checkedAt);
        return false;
    }

    private function sendLogoutNotification(int $userId, string $phone, ?string $lang = null): void
    {
        $resolvedLang = $lang ?? $this->state->getUserLanguage($userId);
        $text = $this->translator->get('session_logged_out_alert', $resolvedLang, ['phone' => $phone]);
        $markup = InlineKeyboard::make([
            [
                InlineKeyboard::button($this->translator->get('btn_add_account', $resolvedLang), 'menu:add_account'),
                InlineKeyboard::button($this->translator->get('btn_accounts', $resolvedLang), 'menu:accounts'),
            ],
            [
                InlineKeyboard::button($this->translator->get('btn_main_menu', $resolvedLang), 'menu:home'),
            ],
        ]);

        try {
            $this->api->sendMessage($userId, $text, $markup);
        } catch (Throwable $e) {
            error_log('[TelegramAdderBot:logout_notify] ' . $e->getMessage());
        }
    }

    private function sendDisconnectedNotification(int $userId, string $phone, string $error, ?string $lang = null): void
    {
        $resolvedLang = $lang ?? $this->state->getUserLanguage($userId);
        $text = $this->translator->get('session_disconnected_alert', $resolvedLang, [
            'phone' => $phone,
            'error' => $error,
        ]);
        $markup = InlineKeyboard::make([
            [
                InlineKeyboard::button($this->translator->get('btn_accounts', $resolvedLang), 'menu:accounts'),
                InlineKeyboard::button($this->translator->get('btn_add_account', $resolvedLang), 'menu:add_account'),
            ],
            [
                InlineKeyboard::button($this->translator->get('btn_main_menu', $resolvedLang), 'menu:home'),
            ],
        ]);

        try {
            $this->api->sendMessage($userId, $text, $markup);
        } catch (Throwable $e) {
            error_log('[TelegramAdderBot:disconnected_notify] ' . $e->getMessage());
        }
    }

    private function isLoggedOutException(Throwable $e): bool
    {
        $rpc = $e instanceof \danog\MadelineProto\RPCErrorException ? (string) $e->rpc : '';
        $haystack = strtoupper($rpc . ' ' . $e->getMessage());
        $codes = [
            'AUTH_KEY_UNREGISTERED',
            'AUTH_KEY_INVALID',
            'AUTH_KEY_DUPLICATED',
            'AUTH_KEY_PERM_EMPTY',
            'SESSION_REVOKED',
            'SESSION_EXPIRED',
            'SESSION_PASSWORD_NEEDED',
            'USER_DEACTIVATED',
            'USER_DEACTIVATED_BAN',
            'PHONE_NUMBER_BANNED',
            'UNAUTHORIZED',
            'NOT AUTHORIZED',
            'NOT LOGGED IN',
            'THIS SESSION WAS LOGGED OUT',
            'SAVED SESSION IS NOT AUTHORIZED',
        ];

        foreach ($codes as $code) {
            if (str_contains($haystack, $code)) {
                return true;
            }
        }

        return false;
    }
}
