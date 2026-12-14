<?php

namespace Charcoal\App\Console\Style;

/**
 * The Charcoal console header: a small flame next to the name, versions and project.
 *
 * Shown above `charcoal list` and `charcoal about`. Uses the `<flame>`
 * and `<muted>` tags (see {@see CharcoalStyle::registerStyles()}).
 */
class Header
{
    /**
     * The flame, traced from the logo with Braille characters (10 wide).
     */
    private const FLAME = [
        '    ⢠⣦    ',
        '    ⣿⣿⣷⣄  ',
        ' ⣀  ⣸⣿⣿⣿⣦⡀',
        '⣸⣿⣿⣿⡿⠋⠹⣿⣿⣧',
        '⣿⣿⣿⠋   ⣿⣿⣿',
        '⠹⣿⣿⣦⣀⣀⣴⣿⣿⠏',
        ' ⠙⠻⢿⣿⣿⡿⠟⠋ ',
    ];

    /**
     * The flame row next to which the text starts.
     */
    private const TEXT_ROW = 2;

    /**
     * The byline, in French on purpose.
     */
    public const BYLINE = 'Fait à Montréal par Locomotive';

    /**
     * Build the header.
     *
     * Without Unicode, the flame and the emoji are left out.
     *
     * @param  string      $version     The Charcoal version.
     * @param  string|null $projectName The project name, if any.
     * @param  boolean     $unicode     Whether the output supports Unicode.
     * @return string
     */
    public static function render(string $version, ?string $projectName, bool $unicode): string
    {
        $details = 'PHP ' . PHP_VERSION;
        if ($projectName !== null && $projectName !== '') {
            $details .= ($unicode ? ' · ' : ' - ') . $projectName;
        }

        $text = [
            sprintf('<flame>Charcoal</> %s', $version),
            sprintf('<muted>%s</>', $details),
            sprintf('<muted>%s</>%s', self::BYLINE, ($unicode ? ' 🚂' : '')),
        ];

        if (!$unicode) {
            return implode("\n", $text);
        }

        $lines = [];
        foreach (self::FLAME as $i => $flame) {
            // The text sits next to the middle rows of the flame.
            if (isset($text[($i - self::TEXT_ROW)])) {
                $lines[] = sprintf('<flame>%s</>   %s', $flame, $text[($i - self::TEXT_ROW)]);
            } else {
                $lines[] = sprintf('<flame>%s</>', rtrim($flame));
            }
        }

        return implode("\n", $lines);
    }
}
