<?php

namespace App\Agent;

/**
 * Who is booking right now, so every voucher says where it came from: typed in the app (none),
 * Klok over /mcp ("klok"), or the in-app assistant after the user's tap ("agent", with its
 * draft). Set around a booking and read by JournalEntry when it is created.
 */
class EntrySource
{
    private static ?string $via = null;

    private static ?string $draftId = null;

    /**
     * @template T
     *
     * @param  callable(): T  $book
     * @return T
     */
    public static function as(string $via, ?string $draftId, callable $book): mixed
    {
        [$oldVia, $oldDraft] = [self::$via, self::$draftId];
        [self::$via, self::$draftId] = [$via, $draftId];

        try {
            return $book();
        } finally {
            [self::$via, self::$draftId] = [$oldVia, $oldDraft];
        }
    }

    public static function via(): ?string
    {
        return self::$via;
    }

    public static function draftId(): ?string
    {
        return self::$draftId;
    }
}
