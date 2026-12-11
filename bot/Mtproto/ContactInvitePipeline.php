<?php

declare(strict_types=1);

namespace App\Mtproto;

use danog\MadelineProto\API;
use Throwable;

/**
 * Executes the contact-assisted member addition pipeline:
 * 1) Add user temporarily to active account contacts (contacts->addContact)
 * 2) Invite user directly into target group/channel (channels->inviteToChannel or messages->addChatUser)
 * 3) Always remove the user from contacts inside finally (contacts->deleteContacts)
 *    regardless of whether the group/channel add succeeds or fails.
 */
final class ContactInvitePipeline
{
    /**
     * @param array{
     *   user_id: ?int,
     *   access_hash: string,
     *   username: ?string,
     *   first_name: string,
     *   last_name: string
     * } $memberMeta
     * @return array{outcome: string, resolved_user: mixed}
     */
    public function execute(
        API $api,
        mixed $targetPeer,
        string $targetType,
        int $chatId,
        mixed $inputUser,
        array $memberMeta,
        string $accountPhone
    ): array {
        $inviteUser = $inputUser;
        $contactAdded = false;

        try {
            $contactResult = $this->addContactWithRetry(
                $api,
                $inputUser,
                $memberMeta['first_name'],
                $memberMeta['last_name']
            );
            $contactAdded = true;

            $upgraded = PeerResolutionHelper::upgradeUserFromUpdates(
                $contactResult,
                (int) ($memberMeta['user_id'] ?? 0)
            );
            if ($upgraded !== null) {
                $inviteUser = $upgraded;
            }
        } catch (Throwable $e) {
            $classified = TelegramErrorClassifier::classifyThrowable($e);
            if (!$classified['is_contact_benign']) {
                throw $e;
            }
        }

        try {
            if (in_array($targetType, ['supergroup', 'channel'], true) || $targetType === '') {
                $inviteRes = $api->channels->inviteToChannel(
                    channel: $targetPeer,
                    users: [$inviteUser],
                );
            } else {
                $inviteRes = $api->messages->addChatUser(
                    chat_id: $chatId,
                    user_id: $inviteUser,
                    fwd_limit: 50,
                );
            }

            $missingInvitees = is_array($inviteRes['missing_invitees'] ?? null)
                ? $inviteRes['missing_invitees']
                : [];
            if ($missingInvitees !== []) {
                return [
                    'outcome' => 'privacy_restricted',
                    'resolved_user' => $inviteUser,
                ];
            }

            return [
                'outcome' => 'added',
                'resolved_user' => $inviteUser,
            ];
        } finally {
            if ($contactAdded) {
                $this->deleteContactSafely($api, $inviteUser, $accountPhone);
            }
        }
    }

    private function addContactWithRetry(API $api, mixed $inputUser, string $firstName, string $lastName): mixed
    {
        try {
            return $api->contacts->addContact(
                add_phone_privacy_exception: false,
                id: $inputUser,
                first_name: $firstName !== '' ? $firstName : 'Member',
                last_name: $lastName,
                phone: '',
            );
        } catch (Throwable $e) {
            $classified = TelegramErrorClassifier::classifyThrowable($e);
            if (str_contains(strtoupper($classified['code']), 'FIRSTNAME_INVALID')) {
                return $api->contacts->addContact(
                    add_phone_privacy_exception: false,
                    id: $inputUser,
                    first_name: 'Member',
                    last_name: '',
                    phone: '',
                );
            }
            throw $e;
        }
    }

    /**
     * Unconditional contact cleanup guard. Never throws or masks primary invite exceptions.
     */
    public function deleteContactSafely(API $api, mixed $userRef, string $accountPhone): void
    {
        if ($userRef === null || $userRef === '' || $userRef === 0) {
            return;
        }

        try {
            $api->contacts->deleteContacts(id: [$userRef]);
        } catch (Throwable $e) {
            $classified = TelegramErrorClassifier::classifyThrowable($e);
            error_log(sprintf(
                '[TelegramAdderBot:contact_cleanup_warn] phone=%s code=%s',
                $accountPhone,
                $classified['code']
            ));
        }
    }
}
