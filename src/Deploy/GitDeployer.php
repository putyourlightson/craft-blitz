<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Deploy;

use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Env;
use CraftCms\Cms\Support\Facades\Template;
use CraftCms\Cms\Support\File;
use Illuminate\Support\Facades\Process;
use PutYourLightsOn\Blitz\Data\SiteUri;
use PutYourLightsOn\Blitz\Http\PageContentType;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\CacheStorage;
use RuntimeException;

readonly class GitDeployer implements Deployer
{
    public function __construct(
        private Sites $sites,
        private Settings $settings,
        private CacheStorage $storage,
        public array $gitRepositories = [],
        public string $commitMessage = 'Blitz auto commit',
        public ?string $username = null,
        public ?string $personalAccessToken = null,
        public ?string $name = null,
        public ?string $email = null,
        public string $commandsBefore = '',
        public string $commandsAfter = '',
        public string $defaultBranch = 'main',
        public string $defaultRemote = 'origin',
    ) {
    }

    public function deployUris(array $siteUris, bool $delete = false): void
    {
        $grouped = [];
        foreach ($siteUris as $siteUri) {
            $grouped[$siteUri->siteId][] = $siteUri;
        }

        foreach ($grouped as $siteId => $group) {
            $site = $this->sites->getSiteById((int)$siteId, true);
            $config = $site === null ? [] : ($this->gitRepositories[$site->uid] ?? []);
            $path = Env::parse($config['repositoryPath'] ?? null);
            if (!$path || !is_dir($path)) {
                continue;
            }

            $path = File::absolutePath($path);
            $remote = ($config['remote'] ?? '') ?: $this->defaultRemote;
            $branch = ($config['branch'] ?? '') ?: $this->defaultBranch;
            $this->runConfiguredCommands($path, $this->commandsBefore);
            $this->git($path, ['switch', '--', $branch]);
            $this->git($path, ['pull', '--no-rebase', '--', $remote, $branch]);

            $changed = [];
            foreach ($group as $siteUri) {
                $file = $this->writePage($path, $siteUri, $delete);
                if ($file !== null) {
                    $changed[] = $file;
                }
            }

            if ($changed !== []) {
                $changed = array_values(array_unique($changed));
                $this->git($path, ['--literal-pathspecs', 'add', '-A', '--', ...$changed]);
                $status = $this->git($path, ['--literal-pathspecs', 'status', '--porcelain', '--', ...$changed]);
                if ($status !== '') {
                    $message = Template::renderString($this->commitMessage);
                    $this->git($path, ['--literal-pathspecs', 'commit', '-m', $message, '--', ...$changed]);
                }
            }

            $this->git($path, ['push', '--', $remote, $branch]);
            $this->runConfiguredCommands($path, $this->commandsAfter);
        }
    }

    private function writePage(string $root, SiteUri $siteUri, bool $delete): ?string
    {
        $path = $root . '/' . $siteUri->uri;
        if (str_starts_with(PageContentType::forUri($siteUri->uri), 'text/html')) {
            $path .= '/index.html';
        }
        $path = File::normalizePath($path);
        if (!$this->withinRepository($path, $root)) {
            return null;
        }

        $value = $this->storage->get($siteUri);
        if ($delete && $value === null && is_file($path)) {
            File::delete($path);

            return substr($path, strlen($root) + 1);
        }
        if (!$delete && $value !== null && (!is_file($path) || file_get_contents($path) !== $value)) {
            File::makeDirectory(dirname($path));
            File::replace($path, $value);

            return substr($path, strlen($root) + 1);
        }

        return null;
    }

    private function withinRepository(string $path, string $root): bool
    {
        if (!str_starts_with($path, $root . '/') || str_contains($path, "\0") || strlen($path) >= PHP_MAXPATHLEN) {
            return false;
        }

        while ($path !== $root) {
            if (is_link($path) || basename($path) === '.git' || strlen(basename($path)) > 255) {
                return false;
            }
            $path = dirname($path);
        }

        return true;
    }

    /** @param list<string> $arguments */
    private function git(string $path, array $arguments): string
    {
        $command = [$this->settings->commands['git'] ?? 'git'];
        $env = ['GIT_TERMINAL_PROMPT' => '0'];
        if ($this->name !== null) {
            array_push($command, '-c', 'user.name=' . Env::parse($this->name));
        }
        if ($this->email !== null) {
            array_push($command, '-c', 'user.email=' . Env::parse($this->email));
        }
        if ($this->personalAccessToken !== null) {
            // Keep credentials out of the repository config and out of Git’s command-line arguments.
            array_push($command, '-c', 'credential.helper=', '-c', 'credential.helper=!f() { printf "username=%s\\npassword=%s\\n" "$BLITZ_GIT_USERNAME" "$BLITZ_GIT_TOKEN"; }; f');
            $env['BLITZ_GIT_USERNAME'] = Env::parse($this->username) ?? 'x-access-token';
            $env['BLITZ_GIT_TOKEN'] = Env::parse($this->personalAccessToken) ?? '';
        }

        $result = Process::path($path)->env($env)->timeout($this->settings->queueJobTtr)->run([...$command, ...$arguments]);
        if ($result->failed()) {
            throw new RuntimeException('Blitz Git deployment failed with exit code ' . $result->exitCode() . '.');
        }

        return trim($result->output());
    }

    private function runConfiguredCommands(string $path, string $commands): void
    {
        foreach (preg_split('/\R/', $commands, flags: PREG_SPLIT_NO_EMPTY) as $command) {
            $result = Process::path($path)->timeout($this->settings->queueJobTtr)->run($command);
            if ($result->failed()) {
                throw new RuntimeException('A configured Blitz deployment command failed with exit code ' . $result->exitCode() . '.');
            }
        }
    }
}
