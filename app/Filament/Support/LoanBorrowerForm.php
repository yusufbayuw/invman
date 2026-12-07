<?php

namespace App\Filament\Support;

use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Illuminate\Database\Eloquent\Builder;

class LoanBorrowerForm
{
    public static function borrower(): Select
    {
        return Select::make('on_behalf_of')
            ->label('Sarpras / pegawai yang diwakili')
            ->getSearchResultsUsing(fn (string $search): array => self::eligibleBorrowers()
                ->where(fn (Builder $query) => $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('username', 'like', '%'.$search.'%'))
                ->with('unit')->orderBy('name')->limit(50)->get()
                ->mapWithKeys(fn (User $user): array => [$user->id => self::label($user)])->all())
            ->getOptionLabelUsing(function ($value): ?string {
                $user = self::eligibleBorrowers()->with('unit')->find($value);

                return $user ? self::label($user) : null;
            })
            ->searchable()->required()->live()
            ->visible(fn (): bool => auth()->user()?->isFacility() ?? false)
            ->helperText('Nama pemohon tetap pegawai yang dipilih; akun Anda dicatat sebagai penginput.');
    }

    public static function reason(): Textarea
    {
        return Textarea::make('override_reason')
            ->label('Alasan input oleh Fasilitas')
            ->required()->minLength(10)->maxLength(2000)
            ->visible(fn (): bool => auth()->user()?->isFacility() ?? false);
    }

    public static function requester(mixed $selected = null): ?User
    {
        $actor = auth()->user();
        if (! $actor?->isFacility()) {
            return $actor;
        }

        return filled($selected) ? self::eligibleBorrowers()->with('unit')->find((int) $selected) : null;
    }

    public static function requiredBorrower(mixed $selected): User
    {
        return self::eligibleBorrowers()->findOrFail((int) $selected);
    }

    private static function eligibleBorrowers(): Builder
    {
        return User::query()->role(config('role.sarpras'))
            ->where('is_enabled', true)->whereNotNull('g001_m001_unit_id');
    }

    private static function label(User $user): string
    {
        return $user->name.' · '.($user->unit?->name ?? '-');
    }
}
