<?php
require_once __DIR__ . '/finance.php';

const CLIENT_SERVICES = ['graphic_design'=>'Graphic design','social_media'=>'Social media management','video_editing'=>'Video editing','content_strategy'=>'Content strategy','newsletter'=>'Newsletter','meta_google_ads'=>'Meta & Google ads','website'=>'Website','seo_blogs'=>'SEO & blogs','ai_seo'=>'AI-SEO','gmb'=>'GMB maintenance','software_app'=>'Software / App','printing'=>'Printing','theater_ads'=>'Theater ads','photoshoot'=>'Photoshoot','podcast'=>'Podcast'];
const CLIENT_DEVELOPMENT_SERVICES = ['website' => 'Website', 'mobile_app' => 'Mobile App', 'software' => 'Software'];
const CLIENT_WEBSITE_PAGE_TYPES = ['single_page' => 'Single Page', 'multiple_page' => 'Multiple Page'];
const CLIENT_APP_PLATFORMS = ['android' => 'Android', 'ios' => 'iOS', 'android_ios' => 'Android & iOS', 'other' => 'Other'];

function client_development_presets(): array
{
    return array_column(rows('SELECT preset_key,page_count,name,platform,description,rate FROM client_development_presets'), null, 'preset_key');
}

function client_development_services(array $client): array
{
    $services = json_decode($client['development_services'] ?? '', true);
    return is_array($services) ? $services : [];
}

function client_development_attributes(string $service, array $input, string $pageType = ''): array
{
    $attributes = [];
    foreach (['name' => 150, 'description' => 500] as $field => $limit) {
        if ($field === 'name' && $service === 'website') continue;
        $value = $input[$field] ?? '';
        if (!is_string($value) || mb_strlen(trim($value)) > $limit) {
            throw new InvalidArgumentException('Enter a valid service ' . $field . ' (up to ' . $limit . ' characters).');
        }
        if (trim($value) !== '') $attributes[$field] = trim($value);
    }
    if ($service === 'mobile_app') {
        $platform = $input['platform'] ?? '';
        if (!is_string($platform) || ($platform !== '' && !isset(CLIENT_APP_PLATFORMS[$platform]))) {
            throw new InvalidArgumentException('Choose a valid app platform.');
        }
        if ($platform !== '') $attributes['platform'] = $platform;
    }
    if ($service === 'website' && ($input['page_count'] ?? '') !== '') {
        $min = $pageType === 'single_page' ? 1 : 2;
        $max = $pageType === 'single_page' ? 1 : 4294967295;
        $pages = filter_var($input['page_count'], FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($pages === false) {
            throw new InvalidArgumentException($pageType === 'single_page' ? 'Single Page must have exactly 1 page.' : 'Enter a whole number of at least 2 pages for Multiple Page.');
        }
        $attributes['page_count'] = $pages;
    }
    return $attributes;
}

function client_development_input(array $input): array
{
    $selected = $input['development_services'] ?? [];
    $rates = $input['development_rates'] ?? [];
    $details = $input['development_details'] ?? [];
    if (!is_array($selected) || !$selected) {
        throw new InvalidArgumentException('Select Website, Mobile App or Software.');
    }
    if (!is_array($rates)) {
        throw new InvalidArgumentException('Enter valid service rates.');
    }
    if (!is_array($details)) {
        throw new InvalidArgumentException('Enter valid service details.');
    }
    foreach ($selected as $key) {
        if (!is_string($key) || !isset(CLIENT_DEVELOPMENT_SERVICES[$key])) {
            throw new InvalidArgumentException('Select a valid development service.');
        }
    }

    $services = [];
    foreach (array_keys(CLIENT_DEVELOPMENT_SERVICES) as $key) {
        if (!in_array($key, $selected, true)) continue;

        $rate = $rates[$key] ?? '';
        $services[$key] = ['rate' => $rate === '' ? null : decimal_money(money_cents($rate))];
        $pageType = '';
        if ($key === 'website') {
            $pageType = $input['website_page_type'] ?? '';
            if (!is_string($pageType) || !isset(CLIENT_WEBSITE_PAGE_TYPES[$pageType])) {
                throw new InvalidArgumentException('Choose Single Page or Multiple Page for the website.');
            }
            $services[$key]['page_type'] = $pageType;
        }
        $serviceDetails = $details[$key] ?? [];
        if (!is_array($serviceDetails)) throw new InvalidArgumentException('Enter valid service details.');
        $services[$key] += client_development_attributes($key, $serviceDetails, $pageType);
    }
    return $services;
}
