<?php

declare(strict_types=1);

namespace App\Domains\Billing\Receipts;

use App\Domains\Billing\Exceptions\CashHandoverRefused;
use App\Domains\Billing\Models\CashHandover;
use finfo;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The bank's deposit slip for cash banked (ADR 0070): a photo or a PDF of
 * up to 5 MB, kept privately beside the gym's expense receipts, so erasing
 * a closed gym's receipts (ADR 0048) takes them too, and shown through
 * links that work for a few minutes.
 */
final class CashHandoverSlip
{
    /**
     * Attach the file as the handover's slip, replacing the one it had.
     *
     * @throws CashHandoverRefused when it is too large or not a photo or PDF
     */
    public function attach(CashHandover $handover, string $bytes): void
    {
        if (strlen($bytes) > ExpenseReceipt::MAX_BYTES) {
            throw CashHandoverRefused::slipTooLarge();
        }

        $type = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $extension = ExpenseReceipt::TYPES[$type] ?? throw CashHandoverRefused::slipNotAccepted();

        $previousPath = $handover->slip_path;
        $path = sprintf('receipts/%d/handovers/%s.%s', $handover->organization_id, Str::uuid()->toString(), $extension);

        self::disk()->put($path, $bytes);
        $handover->forceFill(['slip_path' => $path])->save();

        if ($previousPath !== null) {
            self::disk()->delete($previousPath);
        }
    }

    /**
     * A link to the slip that works for a few minutes, or null when there is none.
     */
    public function urlFor(CashHandover $handover): ?string
    {
        $path = $handover->slip_path;

        return $path === null ? null : self::disk()->temporaryUrl($path, now()->addMinutes(ExpenseReceipt::LINK_MINUTES));
    }

    private static function disk(): Filesystem
    {
        return Storage::disk((string) config('filesystems.photos_disk'));
    }
}
