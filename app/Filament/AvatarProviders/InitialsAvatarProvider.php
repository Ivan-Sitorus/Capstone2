<?php

namespace App\Filament\AvatarProviders;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Illuminate\Database\Eloquent\Model;

/**
 * Renders a record's initials as an inline SVG data URI so the admin panel no
 * longer depends on the external ui-avatars.com service (which the CSP blocks).
 */
class InitialsAvatarProvider implements AvatarProvider
{
    private const MAX_INITIALS = 2;

    public function get(Model $record): string
    {
        $initials = $this->initialsFor(Filament::getNameForDefaultAvatar($record));

        $background = Color::convertToHex(
            FilamentColor::getColor('gray')[950] ?? Color::Gray[950],
        );

        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128" role="img">'
                .'<rect width="128" height="128" rx="64" fill="%s"/>'
                .'<text x="64" y="64" fill="#FFFFFF" font-family="ui-sans-serif, system-ui, sans-serif" font-size="52" font-weight="600" text-anchor="middle" dominant-baseline="central">%s</text>'
                .'</svg>',
            $background,
            htmlspecialchars($initials, ENT_QUOTES | ENT_XML1, 'UTF-8'),
        );

        return 'data:image/svg+xml,'.rawurlencode($svg);
    }

    private function initialsFor(string $name): string
    {
        $initials = str($name)
            ->trim()
            ->explode(' ')
            ->map(static function (string $segment): string {
                // Skip leading punctuation (e.g. "[SYSTEM] Admin") so it never
                // becomes part of the rendered initials.
                $letters = preg_replace('/^[^\p{L}\p{N}]+/u', '', $segment) ?? '';

                return filled($letters) ? mb_substr($letters, 0, 1) : '';
            })
            ->filter()
            ->take(self::MAX_INITIALS)
            ->join('');

        return mb_strtoupper($initials);
    }
}
