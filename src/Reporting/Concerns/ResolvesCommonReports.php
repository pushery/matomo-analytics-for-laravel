<?php

declare(strict_types=1);

namespace MatomoAnalytics\Reporting\Concerns;

/**
 * Curated shortcuts for the most common Reporting API methods, expressed in terms
 * of get(). Shared by the live client and the test fake so faked code can call
 * the same helpers. Anything not covered here is reachable via get('Module.method').
 */
trait ResolvesCommonReports
{
    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    abstract public function get(string $method, array $params = []): ?array;

    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function visitsSummary(array $params = []): ?array
    {
        return $this->get('VisitsSummary.get', $params);
    }

    /**
     * Realtime visitor counters; Matomo wraps the result in a single-element list,
     * which is unwrapped here for convenience.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function liveCounters(int $lastMinutes = 30, array $params = []): ?array
    {
        $result = $this->get('Live.getCounters', array_merge(['lastMinutes' => $lastMinutes], $params));

        $first = $result[0] ?? null;

        return is_array($first) ? $first : $result;
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function lastVisits(int $count = 10, array $params = []): ?array
    {
        return $this->get('Live.getLastVisitsDetails', array_merge(['filter_limit' => $count], $params));
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function topPageUrls(array $params = []): ?array
    {
        return $this->get('Actions.getPageUrls', $params);
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function topPageTitles(array $params = []): ?array
    {
        return $this->get('Actions.getPageTitles', $params);
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function siteSearchKeywords(array $params = []): ?array
    {
        return $this->get('Actions.getSiteSearchKeywords', $params);
    }

    /**
     * The pages visits began on, one row per URL. Matomo groups a page report into folders
     * unless it is asked for the flat form, so this one asks; a `flat` in `$params` still wins.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function entryPageUrls(array $params = []): ?array
    {
        return $this->get('Actions.getEntryPageUrls', array_merge(['flat' => 1], $params));
    }

    /**
     * The pages visits ended on, one row per URL, flat like {@see entryPageUrls()}.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function exitPageUrls(array $params = []): ?array
    {
        return $this->get('Actions.getExitPageUrls', array_merge(['flat' => 1], $params));
    }

    /**
     * The pages visits began on, one row per page title, flat like {@see entryPageUrls()}.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function entryPageTitles(array $params = []): ?array
    {
        return $this->get('Actions.getEntryPageTitles', array_merge(['flat' => 1], $params));
    }

    /**
     * The pages visits ended on, one row per page title, flat like {@see entryPageUrls()}.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function exitPageTitles(array $params = []): ?array
    {
        return $this->get('Actions.getExitPageTitles', array_merge(['flat' => 1], $params));
    }

    /**
     * What visitors searched for and found nothing.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function siteSearchNoResultKeywords(array $params = []): ?array
    {
        return $this->get('Actions.getSiteSearchNoResultKeywords', $params);
    }

    /**
     * How visitors reached one page and where they went from it. Matomo needs the page's full
     * URL; a `pageUrl` in `$params` wins over the argument.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function transitionsForPageUrl(string $pageUrl, array $params = []): ?array
    {
        return $this->get('Transitions.getTransitionsForPageUrl', array_merge(['pageUrl' => $pageUrl], $params));
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function topReferrers(array $params = []): ?array
    {
        return $this->get('Referrers.getWebsites', $params);
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function referrerTypes(array $params = []): ?array
    {
        return $this->get('Referrers.getReferrerType', $params);
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function countries(array $params = []): ?array
    {
        return $this->get('UserCountry.getCountry', $params);
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function deviceTypes(array $params = []): ?array
    {
        return $this->get('DevicesDetection.getType', $params);
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function browsers(array $params = []): ?array
    {
        return $this->get('DevicesDetection.getBrowsers', $params);
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function goals(array $params = []): ?array
    {
        return $this->get('Goals.get', $params);
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function eventCategories(array $params = []): ?array
    {
        return $this->get('Events.getCategory', $params);
    }

    /**
     * A single Custom Dimension report by its Matomo dimension id.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function customDimension(int $idDimension, array $params = []): ?array
    {
        return $this->get('CustomDimensions.getCustomDimension', array_merge(['idDimension' => $idDimension], $params));
    }

    /**
     * Content Tracking impression/interaction counts grouped by content name.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function contentNames(array $params = []): ?array
    {
        return $this->get('Contents.getContentNames', $params);
    }

    /**
     * Content Tracking impression/interaction counts grouped by content piece.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function contentPieces(array $params = []): ?array
    {
        return $this->get('Contents.getContentPieces', $params);
    }

    /*
    |--------------------------------------------------------------------------
    | Optional premium-plugin reports
    |--------------------------------------------------------------------------
    | Thin read adapters for Matomo's licensed premium plugins. They degrade
    | gracefully: if the plugin is not installed, Matomo returns an error
    | envelope and the call yields null (surfaced via lastError()), exactly like
    | any other failed report. Each requires its plugin licensed on the instance.
    */

    /**
     * A/B Testing metrics of one experiment — requires the licensed AbTesting plugin.
     *
     * Matomo requires the experiment's id: pass `idExperiment` in `$params`, or the call
     * fails whether the plugin is licensed or not.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function abTests(array $params = []): ?array
    {
        return $this->get('AbTesting.getMetricsOverview', $params);
    }

    /**
     * Funnel flow for a funnel id — requires the licensed Funnels plugin.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function funnelFlow(int $idFunnel, array $params = []): ?array
    {
        return $this->get('Funnels.getFunnelFlow', array_merge(['idFunnel' => $idFunnel], $params));
    }

    /**
     * Form Analytics overview — requires the licensed FormAnalytics plugin.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function forms(array $params = []): ?array
    {
        return $this->get('FormAnalytics.get', $params);
    }

    /**
     * Media Analytics overview — requires the licensed MediaAnalytics plugin.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function media(array $params = []): ?array
    {
        return $this->get('MediaAnalytics.get', $params);
    }

    /**
     * Cohort retention — requires the licensed Cohorts plugin.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function cohorts(array $params = []): ?array
    {
        return $this->get('Cohorts.getCohorts', $params);
    }

    /**
     * Users Flow — requires the licensed UsersFlow plugin.
     *
     * @param  array<string, scalar>  $params
     * @return array<array-key, mixed>|null
     */
    public function usersFlow(array $params = []): ?array
    {
        return $this->get('UsersFlow.getUsersFlow', $params);
    }
}
