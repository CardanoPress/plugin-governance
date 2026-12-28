<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace PBWebDev\CardanoPress\Governance;

use CardanoPress\Foundation\AbstractProfile;

/** @phpstan-type SavedVote array{option: string, transaction: string, power: int, time: int} */
class Profile extends AbstractProfile
{
    private string $prefix = 'cp_governance_';

    protected function initialize(): void
    {
    }

    public function saveVote(int $proposalId, string $option, string $transaction, int $power): bool
    {
        $time = time();

        return (bool) $this->updateMeta(
            $this->prefix . $proposalId,
            compact('option', 'transaction', 'power', 'time')
        );
    }

    /** @return SavedVote */
    public function getVote(int $proposalId): array
    {
        return self::readVote($this->getMeta($this->prefix . $proposalId, true));
    }

    /**
     * Reads a vote saved by any version: up to 0.3.0 only the option as plain text,
     * then the option and transaction, and since 0.6.0 also the power and time.
     *
     * @param mixed $saved
     * @return SavedVote
     */
    public static function readVote($saved): array
    {
        if (! is_array($saved)) {
            $saved = ['option' => $saved];
        }

        $text = static function (string $part) use ($saved): string {
            $value = $saved[$part] ?? '';

            return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
        };
        $number = static function (string $part) use ($saved): int {
            $value = $saved[$part] ?? 0;

            return is_numeric($value) ? (int) $value : 0;
        };

        return [
            'option' => $text('option'),
            'transaction' => $text('transaction'),
            'power' => $number('power'),
            'time' => $number('time'),
        ];
    }

    public function hasVoted(int $proposalId): string
    {
        return $this->getVote($proposalId)['option'];
    }
}
