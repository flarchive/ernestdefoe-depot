<?php

namespace ErnestDefoe\Depot\Service;

use Carbon\Carbon;
use ErnestDefoe\Depot\Model\File;
use ErnestDefoe\Depot\Model\Version;
use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Log\LoggerInterface;

/**
 * Releases of a file linked to a repository become versions.
 *
 * A Composer package's versions come from Packagist, its notes from the
 * forge (or GitHub, for a repository not moved yet), and only when there is
 * something new: an hour with nothing new asks GitHub nothing. A repository
 * that is not a package is read from GitHub directly, at most daily.
 *
 * The download stays where it is published, so Depot serves no bytes and
 * stores none. Every call has a short timeout and the hourly run is capped.
 */
class GitHub
{
    public const PER_RUN = 30;

    public function __construct(
        private SettingsRepositoryInterface $settings,
        private Counters $counters,
        private LoggerInterface $log,
        private Packagist $packagist,
        private Http $http,
    ) {
    }

    public static function validRepo(string $repo): bool
    {
        return (bool) preg_match('#^[A-Za-z0-9_.-]{1,39}/[A-Za-z0-9_.-]{1,100}$#', $repo);
    }

    /** @return Version[] the versions added */
    public function sync(File $file, ?int $limit = null): array
    {
        if ($file->source !== 'github' || ! $file->repo || ! self::validRepo($file->repo)) {
            return [];
        }

        $file->synced_at = Carbon::now();
        $file->saveQuietly();

        // The first sync brings in the history (up to 30 releases); after that
        // only the newest few can be new.
        $limit ??= $file->versions()->exists() ? 5 : 30;

        $added = $file->package ? $this->fromPackagist($file, $limit) : $this->fromGitHub($file, $limit);

        if ($added) {
            $this->counters->file($file);
        }

        // A repository that publishes a Composer package is installed with
        // Composer: find the package once, then its numbers come from Packagist.
        if (! $file->package && ($package = $this->packagist->detect($file->repo))) {
            $this->packagist->adopt($file, $package);
        }

        // Not on Packagist (installed from the repository itself): the icon
        // comes from the repository's own composer.json instead, read once.
        if (! $file->package && $file->getRawOriginal('icon') === null) {
            $this->iconFromRepo($file);
        }

        return $added;
    }

    /**
     * A Composer package: its versions are Packagist's, which needs no forge
     * and no quota, and only lists public packages. The release notes are
     * read only when there is a version Depot doesn't have yet.
     *
     * @return Version[]
     */
    private function fromPackagist(File $file, int $limit): array
    {
        try {
            $releases = $this->packagist->releases((string) $file->package);
        } catch (\Throwable $e) {
            $this->log->info("[depot] Packagist versions skipped for {$file->package}: ".$e->getMessage());

            return [];
        }

        $known = $file->versions()->pluck('version')->all();
        $new = array_slice(array_values(array_filter($releases, fn ($r) => $r['version'] !== '' && ! in_array($r['version'], $known, true))), 0, $limit);
        if (! $new) {
            return [];
        }

        $notes = $this->notes($file->repo, $limit);
        if ($notes === null) {
            return []; // Tried again next hour, when the notes can be read.
        }

        $added = [];
        // Oldest first, so the newest release ends up as the latest version.
        foreach (array_reverse($new) as $release) {
            $note = $notes[$release['version']] ?? [];
            $added[] = $file->versions()->create([
                'version' => $release['version'],
                'changelog' => Changelog::parse((string) ($note['body'] ?? '')),
                'url' => $release['dist'] ?? "https://github.com/{$file->repo}/releases/tag/{$release['tag']}",
                // The public page, never the forge's (it needs a sign-in).
                'release_url' => "https://github.com/{$file->repo}/releases/tag/".rawurlencode($release['tag']),
                'github_release_id' => $note['github_id'] ?? null,
                'created_at' => Carbon::parse($release['time'] ?? 'now'),
            ]);
        }

        return $added;
    }

    /**
     * Release notes by version, for the newest $limit releases: from the
     * forge (Forgejo, set in the settings) when the repository lives there,
     * else one call to GitHub. Null when neither could be read.
     *
     * @return array<string, array{body: string, github_id?: int}>|null
     */
    private function notes(string $repo, int $limit): ?array
    {
        $forge = rtrim((string) $this->settings->get('ernestdefoe-depot.forge_url'), '/');
        if ($forge !== '') {
            try {
                $releases = json_decode((string) $this->http->get("$forge/api/v1/repos/$repo/releases", [
                    'query' => ['limit' => $limit],
                    'headers' => ['Authorization' => 'token '.$this->settings->get('ernestdefoe-depot.forge_token'), 'Accept' => 'application/json'],
                ])->getBody(), true);

                return $this->byVersion(is_array($releases) ? $releases : [], false);
            } catch (\Throwable $e) {
                // Not moved to the forge yet: GitHub still has its releases.
                if (! ($e instanceof RequestException && $e->getResponse()?->getStatusCode() === 404)) {
                    $this->log->info("[depot] forge releases skipped for $repo: ".$e->getMessage());

                    return null;
                }
            }
        }

        try {
            $releases = json_decode((string) $this->api("repos/$repo/releases", ['query' => ['per_page' => $limit]])->getBody(), true);

            return $this->byVersion(is_array($releases) ? $releases : [], true);
        } catch (\Throwable $e) {
            $this->log->info("[depot] GitHub release notes skipped for $repo: ".$e->getMessage());

            return null;
        }
    }

    /** @return array<string, array{body: string, github_id?: int}> */
    private function byVersion(array $releases, bool $github): array
    {
        $out = [];
        foreach ($releases as $release) {
            $version = mb_substr(ltrim((string) ($release['tag_name'] ?? ''), 'vV'), 0, 40);
            if ($version !== '' && empty($release['draft'])) {
                $out[$version] = ['body' => (string) ($release['body'] ?? '')] + ($github && isset($release['id']) ? ['github_id' => (int) $release['id']] : []);
            }
        }

        return $out;
    }

    /**
     * A repository that is not a Composer package: its releases, and the
     * files attached to them, straight from GitHub (depot:sync-github asks
     * at most once a day for these).
     *
     * @return Version[]
     */
    private function fromGitHub(File $file, int $limit): array
    {
        try {
            // With the forum's token, a member could otherwise name a private
            // repository the token can read and publish its releases here.
            if ($this->settings->get('ernestdefoe-depot.github_token')) {
                $repo = json_decode((string) $this->api("repos/{$file->repo}")->getBody(), true);
                if (! is_array($repo) || ($repo['private'] ?? true) !== false) {
                    $this->log->info("[depot] GitHub sync refused for {$file->repo}: not a public repository");

                    return [];
                }
            }

            $response = $this->api("repos/{$file->repo}/releases", ['query' => ['per_page' => $limit]]);
            $releases = json_decode((string) $response->getBody(), true) ?: [];
        } catch (\Throwable $e) {
            $this->log->info("[depot] GitHub sync skipped for {$file->repo}: ".$e->getMessage());

            return [];
        }

        $known = $file->versions()->whereNotNull('github_release_id')->pluck('github_release_id')->all();
        $numbers = $file->versions()->pluck('version')->all();
        $added = [];

        // Oldest first, so the newest release ends up as the latest version.
        foreach (array_reverse($releases) as $release) {
            if (! empty($release['draft']) || ! empty($release['prerelease']) || in_array($release['id'], $known, false)) {
                continue;
            }

            $asset = $release['assets'][0] ?? null;
            $digest = $asset['digest'] ?? null;
            $version = mb_substr(ltrim((string) ($release['tag_name'] ?? ''), 'vV'), 0, 40);

            if ($version === '' || in_array($version, $numbers, true)) {
                continue;
            }
            $numbers[] = $version;

            $added[] = $file->versions()->create([
                'version' => $version,
                'changelog' => Changelog::parse((string) ($release['body'] ?? '')),
                'url' => $asset['browser_download_url'] ?? ($release['zipball_url'] ?? $release['html_url']),
                'release_url' => $release['html_url'] ?? null,
                'filename' => $asset['name'] ?? null,
                'size' => (int) ($asset['size'] ?? 0),
                'sha256' => is_string($digest) && str_starts_with($digest, 'sha256:') ? substr($digest, 7) : null,
                'github_release_id' => $release['id'],
                'created_at' => Carbon::parse($release['published_at'] ?? 'now'),
            ]);
        }

        return $added;
    }

    /** The extension icon from the repository's composer.json, for a file Packagist doesn't know. */
    private function iconFromRepo(File $file): void
    {
        try {
            $raw = (string) $this->api("repos/{$file->repo}/contents/composer.json", [
                'headers' => ['Accept' => 'application/vnd.github.raw'],
            ])->getBody();
            $composer = json_decode($raw, true);
        } catch (\Throwable $e) {
            return; // asked again on the next sync
        }

        $file->icon = File::cleanIcon(is_array($composer) ? ($composer['extra']['flarum-extension']['icon'] ?? null) : null);
        $file->saveQuietly();
    }

    /** A GitHub API call, with the forum's token when it has one. */
    private function api(string $path, array $options = []): \Psr\Http\Message\ResponseInterface
    {
        $headers = ['Accept' => 'application/vnd.github+json'];
        if ($token = $this->settings->get('ernestdefoe-depot.github_token')) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->http->get('https://api.github.com/'.$path, array_replace_recursive(['headers' => $headers], $options));
    }
}
