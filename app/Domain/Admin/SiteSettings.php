<?php

namespace App\Domain\Admin;

use App\Domain\Frontend\HomePolicy;
use App\Domain\Media\SiteIcon;
use Illuminate\Support\Facades\Validator;

class SiteSettings
{
    public const GENERAL = ['demoMode' => 'Development preview banner and noindex', 'siteName' => 'Site name', 'organizationName' => 'Organization name', 'contactEmail' => 'Contact email', 'googleAnalyticsId' => 'Google Analytics ID (stored; activation requires privacy review)', 'searchConsoleVerification' => 'Search Console verification', 'logo' => 'Logo URL', 'favicon' => 'Site Icon / Favicon', 'defaultSocialImage' => 'Default social image URL', 'defaultAuthorId' => 'Default author', 'defaultTitle' => 'Default SEO title', 'defaultDescription' => 'Default meta description', 'affiliateDisclosure' => 'Affiliate disclosure', 'defaultMedicalDisclaimer' => 'Default medical disclaimer', 'footerText' => 'Footer description', 'brandTagline' => 'Brand tagline', 'searchPlaceholder' => 'Search placeholder', 'trustMessages' => 'Trust messages', 'defaultCtaText' => 'Default affiliate CTA text', 'methodTitle' => 'How We Choose Products heading', 'methodMessage' => 'How We Choose Products message', 'methodLinkText' => 'Selection process link text', 'methodLinkUrl' => 'Selection process destination'];

    public const HOME = ['heroTitle' => 'Hero title (new lines supported)', 'heroSubtitle' => 'Hero subtitle', 'heroImage' => 'Hero image URL', 'heroButtonText' => 'Button text', 'heroButtonUrl' => 'Button destination', 'heroSecondaryText' => 'Secondary button text', 'heroSecondaryUrl' => 'Secondary button destination', 'methodTitle' => 'How We Choose Products heading', 'methodMessage' => 'How We Choose Products message', 'methodLinkText' => 'Selection process link text', 'methodLinkUrl' => 'Selection process destination'];

    public function reference(): array
    {
        static $reference;

        return $reference ??= json_decode(file_get_contents(database_path('schema/site-settings-reference.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function publication(array $settings): array
    {
        $old = [
            'heroTitle' => ["Good things.\nFor your best friend.", 'Better products for happier pets.', 'Everything your pet needs, thoughtfully chosen.'],
            'heroSubtitle' => ['Thoughtful essentials, helpful guides, and a little more joy in every day together.', 'Discover useful products, buying guides, and practical pet advice for life with your best friend.'],
            'heroButtonText' => ['Explore dog essentials', 'Explore buying guides'], 'heroButtonUrl' => ['/dogs'],
            'defaultTitle' => ['Petsmartinn | Good things for your best friend'],
            'defaultDescription' => ['Discover thoughtful pet essentials, practical buying guides, and advice for happier days together.'],
        ];
        $defaults = $this->reference()['defaultSettings'];
        foreach ($old as $key => $values) {
            if (in_array($settings[$key] ?? null, $values, true)) {
                $settings[$key] = $defaults[$key];
            }
        }
        if (($settings['sectionOrder'] ?? null) === ['pets', 'categories', 'products', 'brands', 'guides', 'advice', 'newsletter']) {
            $settings['sectionOrder'] = $defaults['sectionOrder'];
        }

        return $settings;
    }

    public function resolved(mixed $stored): array
    {
        $stored = (array) ($stored ?? []);
        $reference = $this->reference();
        $defaults = $reference['defaultHomeSections'];
        $alias = fn ($key) => $key === 'products' ? 'best' : $key;
        $order = is_array($stored['sectionOrder'] ?? null) ? array_values(array_unique(array_map($alias, $stored['sectionOrder']))) : array_column($defaults, 'id');
        $hidden = array_map($alias, $stored['hiddenSections'] ?? []);
        $home = $stored['homepageSections'] ?? null;
        if (! is_array($home)) {
            $home = [];
            foreach ($order as $id) {
                $default = collect($defaults)->firstWhere('id', $id);
                if ($default) {
                    $home[] = [...$default, 'enabled' => ! in_array($id, $hidden, true), 'contentIds' => [], 'categoryIds' => []];
                }
            }
        }
        $home = array_map(fn ($section) => (array) $section, $home);
        foreach ($defaults as $default) {
            if (! in_array($default['id'], array_column($home, 'id'), true) && ! in_array($default['id'], ['dog-products', 'cat-products', 'editor-picks'], true)) {
                $home[] = [...$default, 'enabled' => false];
            }
        }

        $defaultSettings = (array) json_decode(file_get_contents(database_path('schema/site-settings-reference.json')), false, 512, JSON_THROW_ON_ERROR)->defaultSettings;

        return $this->publication([...$defaultSettings, ...$stored, 'homepageSections' => app(HomePolicy::class)->withDiscoverySections($home)]);
    }

    public function validate(array $value): void
    {
        $rules = [];
        foreach (array_unique([...array_keys(self::GENERAL), ...array_keys(self::HOME)]) as $key) {
            $rules[$key] = ['sometimes', 'string'];
        }
        $rules['favicon'] = ['sometimes', 'bail', 'string', function ($attribute, $input, $fail) {
            if (! app(SiteIcon::class)->allowed($input)) {
                $fail('Choose a square media-library image from 512 to 2000 pixels, or leave blank for the original Petsmartinn icon.');
            }
        }];
        $rules['demoMode'] = ['sometimes', 'boolean:strict'];
        $rules['trustMessages'] = ['sometimes', 'array'];
        $rules['trustMessages.*'] = ['string'];
        foreach (['siteName', 'organizationName', 'defaultTitle', 'heroTitle'] as $key) {
            $rules[$key] = ['sometimes', 'required', 'string', 'min:2'];
        }
        $rules['affiliateDisclosure'] = ['sometimes', 'required', 'string', 'min:10'];
        $rules['defaultCtaText'] = ['sometimes', 'string', 'max:100'];
        $rules['googleAnalyticsId'] = ['sometimes', 'string', 'regex:/^(G-[A-Z0-9]+)?$/D'];
        $rules['contactEmail'] = ['sometimes', 'string', function ($attribute, $input, $fail) {
            if ($input !== '' && ! filter_var($input, FILTER_VALIDATE_EMAIL)) {
                $fail('Enter a valid contact email or leave it blank.');
            }
        }];
        foreach (['featuredProductIds', 'featuredCategoryIds', 'featuredBrandIds', 'featuredContentIds', 'sectionOrder', 'hiddenSections'] as $key) {
            $rules[$key] = ['sometimes', 'array'];
            $rules[$key.'.*'] = ['string'];
        }
        $rules['homepageSections'] = ['sometimes', 'array'];
        $rules['homepageSections.*'] = ['array'];
        $rules['homepageSections.*.id'] = ['required', 'string', 'distinct', 'in:'.implode(',', array_keys($this->reference()['homeSectionNames']))];
        $rules['homepageSections.*.title'] = ['present', 'string', 'max:200'];
        $rules['homepageSections.*.enabled'] = ['required', 'boolean:strict'];
        foreach (['contentIds', 'categoryIds'] as $key) {
            $rules['homepageSections.*.'.$key] = ['present', 'array'];
            $rules['homepageSections.*.'.$key.'.*'] = ['string'];
        }
        $data = $value;
        if (isset($data['homepageSections']) && is_array($data['homepageSections'])) {
            $data['homepageSections'] = array_map(fn ($s) => is_object($s) ? (array) $s : $s, $data['homepageSections']);
        }
        Validator::make($data, $rules)->validate();
    }

    public function matches(string $id, mixed $article): bool
    {
        $types = ['dog-food' => 'BUYING_GUIDE', 'health' => 'HEALTH', 'journal' => 'BLOG', 'best' => 'BEST_GUIDE', 'reviews' => 'REVIEW', 'comparisons' => 'COMPARISON', 'guides' => 'BUYING_GUIDE', 'dog-breeds' => 'DOG_BREED', 'cat-breeds' => 'CAT_BREED', 'advice' => 'ADVICE'];

        return (! isset($types[$id]) || data_get($article, 'type') === $types[$id]) && (! str_starts_with($id, 'dog-') || data_get($article, 'species') === 'dogs') && (! str_starts_with($id, 'cat-') || data_get($article, 'species') === 'cats') && (! str_ends_with($id, '-guides') || in_array(data_get($article, 'type'), ['BEST_GUIDE', 'BUYING_GUIDE', 'HOW_TO'], true));
    }
}
