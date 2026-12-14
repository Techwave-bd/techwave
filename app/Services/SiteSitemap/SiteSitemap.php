<?php

namespace App\Services\SiteSitemap;

use App\Models\Blog;
use App\Models\Product;
use App\Models\Project;
use App\Models\Service;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Sitemap\Sitemap;
use Spatie\Sitemap\Tags\Url;

class SiteSitemap
{
    public function groups(): array
    {
        $groups = ['Pages' => [], 'Tools' => []];
        foreach (['home', 'client.services', 'client.projects', 'client.tools.index',
            'client.blogs', 'client.about', 'client.contact', 'client.live-tv',
            'client.terms-conditions', 'client.privacy-policy', 'client.products.index', 'client.sitemap'] as $name) {
            $groups['Pages'][route($name)] = ['title' => match ($name) {
                'home' => 'Home',
                'client.live-tv' => 'Live TV',
                default => Str::headline(trim(Route::getRoutes()->getByName($name)->uri(), '/')),
            }];
        }

        foreach (Route::getRoutes() as $route) {
            if ($route->named('client.tools.*') && in_array('GET', $route->methods(), true)
                && str_starts_with($route->uri(), 'tools/') && ! $route->parameterNames() && empty(array_diff($route->middleware(), ['web']))) {
                $title = Str::headline(basename($route->uri()));
                $groups['Tools'][route($route->getName())] = [
                    'title' => str_replace(['Pdf', 'Qr', 'Seo', 'Bg', 'Vcard'], ['PDF', 'QR', 'SEO', 'Background', 'vCard'], $title),
                ];
            }
        }

        foreach ([
            'Services' => [Service::where('is_active', true), 'client.services.details', 'card_title'],
            'Projects' => [Project::where('is_active', true), 'client.projects.details', 'title'],
            'Blogs' => [Blog::where('is_active', true), 'client.blogs.details', 'title'],
            'Products' => [Product::published(), 'client.products.show', 'name'],
        ] as $label => [$query, $name, $title]) {
            $groups[$label] = [];
            foreach ($query->orderBy('id')->get(['slug', 'updated_at', $title]) as $page) {
                $groups[$label][route($name, ['slug' => $page->slug])] = [
                    'title' => $page->$title,
                    'modified' => $page->updated_at,
                ];
            }
        }

        return $groups;
    }

    public function generate(bool $force = false): array
    {
        $groups = $this->groups();

        // Compare the public inventory on every request, including after bulk edits.
        $key = 'sitemap:v1:'.hash('sha256', json_encode($groups, JSON_THROW_ON_ERROR));
        if (! $force && ($cached = Cache::get($key))) {
            return $cached;
        }

        $map = Sitemap::create();
        foreach ($groups as $pages) {
            foreach ($pages as $location => $page) {
                $tag = Url::create($location);
                if (isset($page['modified'])) {
                    $tag->setLastModificationDate($page['modified']);
                }
                $map->add($tag);
            }
        }

        $result = [
            'xml' => $map->render(),
            'counts' => array_map('count', $groups),
            'generated' => now()->toDayDateTimeString(),
        ];
        Cache::put($key, $result, now()->addHour());

        return $result;
    }
}
