<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Actions;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\UniqueConstraintViolationException;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Events\SettingsChangedEvent;
use Mozex\Campaigns\Mcp\CampaignsServer;
use Mozex\Campaigns\Models\StoredSetting;
use Mozex\Campaigns\Support\AfterCommit;
use Mozex\Campaigns\Support\DatabaseErrors;
use Mozex\Campaigns\Support\Settings;
use PDOException;

/**
 * Replaces the app's house rules for agents: the people's own text, which
 * the MCP server's instructions carry after the package's and the app's
 * (campaigns.mcp.instructions) and the overview carries whole. Every version
 * is kept with who wrote it, and SettingsChangedEvent tells the alert of the
 * change, since a text every later session follows must never change
 * unseen.
 *
 * The new text names the version it was written from, so a change made
 * meanwhile is refused rather than overwritten. A text that would take the
 * instructions past what a client keeps is refused here, so a stored text
 * never stops the server. Line breaks stay; every other control character,
 * and the line and paragraph separators, are refused, since each costs six
 * characters in an answer.
 */
class SetHouseRulesAction
{
    /**
     * Returns the new version.
     *
     * @param  ?string  $text  the whole new text; null clears the rules
     * @param  int  $replaces  the version it was written from; 0 when there were none
     * @param  ?string  $by  who wrote it, kept with the version
     *
     * @throws CampaignsException
     */
    public function execute(?string $text, int $replaces, ?string $by = null): int
    {
        if ($replaces < 0) {
            throw CampaignsException::invalidHouseRules('replaces is the version the text was written from, 0 when there were none');
        }

        $text = static::clean($text);
        $version = $replaces + 1;

        if ($text !== null && mb_strlen($text) > ($room = CampaignsServer::houseRulesRoom($version))) {
            throw CampaignsException::houseRulesTooLong(mb_strlen($text), $room, CampaignsServer::INSTRUCTIONS_LIMIT);
        }

        $connection = (new StoredSetting)->getConnection();
        $previous = null;

        try {
            $connection->transaction(function () use ($text, $replaces, $version, $by, &$previous): void {
                // Read again here, never what the request read before.
                $newest = StoredSetting::query()->where('key', Settings::HOUSE_RULES)->orderByDesc('version')->first();

                if (($newest->version ?? 0) !== $replaces) {
                    throw CampaignsException::houseRulesChangedMeanwhile($newest->version ?? 0);
                }

                $previous = $newest?->value['value'] ?? null;

                StoredSetting::query()->create([
                    'key' => Settings::HOUSE_RULES,
                    'value' => $text === null ? null : ['value' => $text],
                    'version' => $version,
                    'changed_by' => $by === null ? null : mb_substr($by, 0, 255),
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw CampaignsException::houseRulesChangedMeanwhile($version);
        } catch (PDOException $exception) {
            // An outer transaction retries a deadlock itself.
            if ($exception instanceof DeadlockException && $connection->transactionLevel() > 0 || ! DatabaseErrors::isConcurrency($exception)) {
                throw $exception;
            }

            throw CampaignsException::houseRulesChangedMeanwhile($version);
        }

        Settings::current()->forget();
        AfterCommit::dispatch($connection, new SettingsChangedEvent([Settings::HOUSE_RULES => ['from' => $previous, 'to' => $text]], $by));

        return $version;
    }

    /**
     * The text as stored: line breaks as \n, trimmed.
     *
     * @throws CampaignsException for a blank text or a character an answer escapes
     */
    public static function clean(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            throw CampaignsException::invalidHouseRules('they aren\'t UTF-8 text');
        }

        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));

        if ($text === '') {
            throw CampaignsException::invalidHouseRules('they are blank; give null to clear them');
        }

        if (preg_match('/[^\P{Cc}\n]|[\x{2028}\x{2029}]/u', $text) === 1) {
            throw CampaignsException::invalidHouseRules('they hold a control character (a tab, say) or a line or paragraph separator; only line breaks are kept');
        }

        return $text;
    }
}
