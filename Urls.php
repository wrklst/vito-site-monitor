<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor;

/**
 * The addresses of the plugin's pages.
 *
 * They are built from paths, never from route names: Vito caches its routes in production, and routes a plugin
 * adds afterwards cannot be found by name there.
 */
class Urls
{
    public const string PREFIX = 'site-monitor';

    /** The states of all sites of a project, for programs, with an API key of Vito. */
    public const string API_PROJECT = 'api/projects/{project}/site-monitor';

    /** The same for the sites of one server. */
    public const string API_SERVER = 'api/projects/{project}/servers/{server}/site-monitor';

    /**
     * @param  array<string, mixed>  $query
     */
    public static function index(array $query = []): string
    {
        return self::to('', $query);
    }

    /**
     * An address below the page's own.
     *
     * @param  array<string, mixed>  $query
     */
    public static function to(string $path, array $query = []): string
    {
        $query = array_filter($query, fn (mixed $value): bool => $value !== null && $value !== '');

        return url('/'.self::PREFIX.($path === '' ? '' : '/'.ltrim($path, '/'))).($query === [] ? '' : '?'.http_build_query($query));
    }

    /**
     * The page inside Vito's layout, where the navigation script is switched on; its own page otherwise.
     */
    public static function inVito(): string
    {
        return config('site-monitor.vito_navigation', true) ? url('/servers?site-monitor=all') : self::index();
    }

    /**
     * The address of a static file of the plugin. It carries a stamp of the file, so browsers fetch a new version
     * after an update and keep the current one otherwise.
     */
    public static function asset(string $file): string
    {
        $path = __DIR__.'/resources/assets/'.$file;

        return url('/'.self::PREFIX.'/assets/'.substr(md5((string) @filemtime($path).$file), 0, 10).'/'.$file);
    }

    public static function servers(): string
    {
        return url('/servers');
    }
}
