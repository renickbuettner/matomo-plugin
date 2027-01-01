<?php namespace Renick\Matomo\Components;

use Cms\Classes\CodeBase;
use Cms\Classes\ComponentBase;
use Renick\Matomo\Models\Settings;

class MatomoJs extends ComponentBase
{
    private $settings;

    public function __construct(?CodeBase $cmsObject = null, $properties = [])
    {
        $this->settings = Settings::instance();
        parent::__construct($cmsObject, $properties);
    }

    public function componentDetails()
    {
        return [
            'name' => 'renick.matomo::lang.components.matomojs.name',
            'description' => 'renick.matomo::lang.components.matomojs.description',
        ];
    }

    public function matomoSiteId(): string
    {
        return $this->settings->matomo_site_id ?? "";
    }

    public function remoteUrl(): string
    {
        $url = trim((string) ($this->settings->remote_url ?? ""));
        return $url === "" || substr($url, -1) === "/" ? $url : "{$url}/";
    }

    public function useCookies(): bool
    {
        return $this->settings->use_cookies ?? false;
    }

    /** Without an address and a site id there is nothing to load. */
    public function isReady(): bool
    {
        return $this->remoteUrl() !== '' && (int) $this->matomoSiteId() > 0;
    }

    public function isLoggedInAdmin(): bool {
        return $this->settings->isLoggedInAdmin();
    }
}
