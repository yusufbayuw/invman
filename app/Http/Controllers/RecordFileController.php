<?php

namespace App\Http\Controllers;

use App\Filament\Resources;
use App\Models;
use App\Services\LoanHandoverQrService;
use App\Services\ApplicationSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/** Resolve a fixed record/field pair; no caller-supplied storage path or disk. */
class RecordFileController extends Controller
{
    public function __invoke(Request $request, string $kind, string $id): Response
    {
        $user = $request->user();
        abort_unless($user?->is_enabled, 404);
        $legacyDisk = config('filament.default_filesystem_disk', 'public');

        if (in_array($kind, ['activity', 'activity-checklist'], true)) {
            $activity = Models\G004M008Activity::query()->findOrFail($id);
            abort_unless(Resources\G004M008ActivityResource::canView($activity)
                && ($user->isFacility() || $user->belongsToUnit($activity->g001_m001_unit_id)), 404);
            if ($kind === 'activity') {
                return $this->serve($request, $activity->attachment, 'loan-request-attachments/', $legacyDisk, true);
            }

            return $this->serve($request, $activity->return_checklist?->photo, 'loan-return-checklists/', 'local');
        }

        if (in_array($kind, ['handover', 'checkout-photo', 'return-photo'], true)) {
            $class = match ($kind) {
                'handover' => Models\LoanHandoverReceipt::class,
                'checkout-photo' => Models\LoanCheckoutChecklist::class,
                'return-photo' => Models\LoanReservationChecklist::class,
            };
            $record = $class::query()->findOrFail($id);
            abort_unless(in_array($record->reservation_type, ['item', 'room', 'vehicle'], true), 404);
            $qr = app(LoanHandoverQrService::class);
            $reservation = $qr->resolve($record->reservation_type, $record->reservation_id);
            abort_unless($qr->canView($user, $reservation)
                && (string) $reservation->g004_m008_activity_id === (string) $record->g004_m008_activity_id, 404);
            if ($kind === 'handover') {
                abort_unless(in_array($record->direction, ['checkout', 'return'], true), 404);
                $relation = $record->direction === 'checkout' ? 'outboundReceipt' : 'returnReceipt';
                abort_unless($reservation->{$relation}()->whereKey($record->id)->exists(), 404);

                return $this->serve($request, $record->proof_path, 'loan-'.$record->direction.'-receipts/', 'local');
            }
            $relation = $kind === 'checkout-photo' ? 'outboundChecklists' : 'returnChecklists';
            abort_unless($reservation->{$relation}()->whereKey($record->id)->exists(), 404);

            return $this->serve($request, $record->photo, $kind === 'checkout-photo' ? 'loan-checkout-checklists/' : 'loan-return-checklists/', 'local');
        }

        // Use the same scoped resource query, module gate and policy as the page.
        $mapping = [
            'building' => [Resources\G003M004BuildingResource::class, 'photo', 'building-photos/', true],
            'floor' => [Resources\G003M005FloorResource::class, 'map', 'floor-maps/', true],
            'room' => [Resources\G003M006RoomResource::class, 'photo', 'room-photos/', true],
            'item-history' => [Resources\G007M013ItemHistoryResource::class, 'photo', 'item-history/', false],
            'room-history' => [Resources\G007M014RoomHistoryResource::class, 'photo', 'room-history/', false],
            'vehicle-history' => [Resources\G007M021VehicleHistoryResource::class, 'photo', 'vehicle-history/', false],
            'item-checklist' => [Resources\G009M022ItemInstanceChecklistResource::class, 'photo', 'item-checklists/', true],
            'room-checklist' => [Resources\G009M023RoomChecklistResource::class, 'photo', 'room-checklists/', false],
            'vehicle-checklist' => [Resources\G009M024VehicleChecklistResource::class, 'photo', 'vehicle-checklists/', false],
        ];
        abort_unless(isset($mapping[$kind]), 404);
        [$resource, $field, $prefix, $rootLegacy] = $mapping[$kind];
        $record = $resource::getEloquentQuery()->findOrFail($id);
        abort_unless($resource::canView($record), 404);

        return $this->serve($request, $record->{$field}, $prefix, $legacyDisk, $rootLegacy);
    }

    public function chat(Request $request, string $message): Response
    {
        $user = $request->user();
        abort_unless($user?->is_enabled && app(ApplicationSettings::class)->chatEnabled(), 404);
        $record = Models\ChMessage::query()->whereKey($message)->where(fn ($query) => $query
            ->where('from_id', $user->id)->orWhere('to_id', $user->id))->firstOrFail();
        $attachment = json_decode((string) $record->attachment, true);
        $file = $attachment['new_name'] ?? null;
        abort_unless(is_string($file) && basename($file) === $file, 404);
        $prefix = trim(config('chatify.attachments.folder'), '/').'/';

        return $this->serve($request, $prefix.$file, $prefix, config('chatify.storage_disk_name'), false, $attachment['old_name'] ?? null, false);
    }

    private function serve(Request $request, ?string $path, string $prefix, string $preferredDisk, bool $rootLegacy = false, ?string $originalName = null, bool $legacyFallback = true): Response
    {
        abort_unless($path && ! str_contains($path, '..') && ! str_contains($path, '\\')
            && preg_match('~^[A-Za-z0-9_./ -]+$~D', $path)
            && (str_starts_with($path, $prefix) || ($rootLegacy
                && preg_match('~^(?:[0-9A-HJKMNP-TV-Z]{26}|[A-Za-z0-9]{40}|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\.[A-Za-z0-9]+$~iD', $path))), 404);

        // Only these existing local filesystem disks are supported. Never
        // expose an arbitrary remote URL, symlink escape, or storage path.
        $disks = in_array($preferredDisk, ['local', 'public'], true) ? [$preferredDisk] : [];
        if ($legacyFallback && $preferredDisk === 'local' && config('filament.default_filesystem_disk') === 'public' && str_starts_with($path, $prefix)) {
            $disks[] = 'public'; // compatibility for older handover uploads
        }

        foreach ($disks as $name) {
            $disk = Storage::disk($name);
            if (! $disk->exists($path)) {
                continue;
            }
            $root = realpath($disk->path(''));
            $absolute = realpath($disk->path($path));
            abort_unless($root && $absolute && str_starts_with($absolute, $root.DIRECTORY_SEPARATOR)
                && is_file($absolute), 404);
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($absolute) ?: 'application/octet-stream';
            $inline = in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp',
                'image/bmp', 'image/avif', 'text/plain', 'text/csv', 'application/json', 'text/xml', 'application/xml',
                'video/mp4', 'video/webm', 'audio/mpeg', 'audio/wav', 'audio/ogg'], true);
            // Never serve active HTML/SVG or arbitrary executable MIME inline.
            $headers = [
                'Content-Type' => $inline ? $mime : 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => 'sandbox',
                'X-Frame-Options' => 'SAMEORIGIN',
                'Referrer-Policy' => 'no-referrer',
            ];
            $filename = trim(str_replace(["\r", "\n", '/', chr(92)], '', $originalName ?: basename($path))) ?: 'file';
            $response = response()->file($absolute, $headers);
            $response->setContentDisposition(
                $request->boolean('download') || ! $inline ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE,
                $filename, 'file',
            );
            $response->headers->set('Cache-Control', 'private, no-store, no-cache, max-age=0');
            $response->headers->set('Pragma', 'no-cache');

            return $response;
        }

        abort(404);
    }
}
