<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Checks;

/**
 * Decides whether an answer means the site is up.
 */
class Judge
{
    /**
     * What WordPress shows when PHP died or the database is gone, in the languages it is known in here. Some
     * sites, caches and CDNs deliver these pages with status 200.
     *
     * @var array<string, string>
     */
    private const array WORDPRESS = [
        'There has been a critical error on this website' => 'There has been a critical error on this website',
        'There has been a critical error on your website' => 'There has been a critical error on your website',
        'Error establishing a database connection' => 'Error establishing a database connection',
        'Es gab einen kritischen Fehler auf' => 'Es gab einen kritischen Fehler auf deiner Website',
        'Fehler beim Aufbau einer Datenbankverbindung' => 'Fehler beim Aufbau einer Datenbankverbindung',
    ];

    /**
     * @return array{bool, string, string} whether it is fine, the reason, and the reason in words
     */
    public function judge(int $status, string $body, StatusCodes $accepted, ?string $mustContain = null): array
    {
        $wordpress = self::wordpressError($body);

        if (! $accepted->accepts($status)) {
            return [false, Result::HTTP_STATUS, "HTTP {$status}".($wordpress === null ? '' : " with the WordPress error page \"{$wordpress}\"")];
        }

        if ($wordpress !== null) {
            return [false, Result::WORDPRESS_ERROR, "HTTP {$status}, but the page is the WordPress error page \"{$wordpress}\""];
        }

        if ($mustContain !== null && $mustContain !== '' && stripos($body, $mustContain) === false) {
            return [false, Result::BODY_MISSING, "HTTP {$status}, but the text \"{$mustContain}\" is not in the answer"];
        }

        return [true, Result::OK, "HTTP {$status}"];
    }

    /**
     * The error WordPress shows, where the answer is such a page.
     *
     * The words alone are not enough: an article about the error has them too. The page WordPress sends is small
     * and marked as its error page.
     */
    public static function wordpressError(string $body): ?string
    {
        if ($body === '') {
            return null;
        }

        $isErrorPage = strlen($body) < 16384 || (str_contains($body, 'id="error-page"') && str_contains($body, 'wp-die-message'));

        if (! $isErrorPage) {
            return null;
        }

        foreach (self::WORDPRESS as $needle => $name) {
            if (stripos($body, $needle) !== false) {
                return $name;
            }
        }

        return null;
    }
}
