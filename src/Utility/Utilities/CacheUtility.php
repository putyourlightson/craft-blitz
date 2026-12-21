<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Utility\Utilities;

use CraftCms\Cms\Cp\Components\Button as CpButton;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Combobox;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\Spacing;
use CraftCms\Cms\Ui\Nodes\Button;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Form;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Nodes\Scope;
use CraftCms\Cms\Ui\Nodes\Separator;
use CraftCms\Cms\Ui\Nodes\TemplateContent;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Utility;
use Override;
use PutYourLightsOn\Blitz\Deploy\DummyDeployer;
use PutYourLightsOn\Blitz\Purge\DummyPurger;
use PutYourLightsOn\Blitz\Settings;
use PutYourLightsOn\Blitz\Storage\PageCache;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

class CacheUtility extends Utility
{
    private const array ACTIONS = [
        'clear' => ['Clear cache', 'Deletes all cached pages.'],
        'flush' => ['Flush cache', 'Deletes all cache records from the database.'],
        'generate' => ['Generate cache', 'Generates all cacheable pages.'],
        'generate-site' => ['Generate site cache', 'Generates all cacheable pages in the selected site.'],
        'generate-urls' => ['Generate cached URLs', 'Generates cacheable pages matching the provided URLs.'],
        'generate-tagged' => ['Generate tagged cache', 'Generates cacheable pages with the selected tags.'],
        'purge' => ['Purge cache', 'Deletes all cached pages from the reverse proxy.'],
        'deploy' => ['Deploy to remote', 'Deploys all cached files to the remote location.'],
        'refresh' => ['Refresh cache', 'Refreshes all pages according to the “Refresh Mode”.'],
        'refresh-expired' => ['Refresh expired cache', 'Refreshes pages that have expired since they were cached.'],
        'refresh-site' => ['Refresh site cache', 'Refreshes all pages in the selected site.'],
        'refresh-urls' => ['Refresh cached URLs', 'Refreshes cached pages matching the provided URLs.'],
        'refresh-tagged' => ['Refresh tagged cache', 'Refreshes cached pages with the selected tags.'],
    ];

    #[Override]
    public static function id(): string
    {
        return 'blitz-cache';
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Blitz Cache', category: 'blitz');
    }

    #[Override]
    public static function icon(): ?string
    {
        return dirname(__DIR__, 2) . '/icon-mask.svg';
    }

    #[Override]
    public static function ui(): ?Ui
    {
        return self::actionUi();
    }

    /** @param list<string>|null $operations */
    public static function actionUi(?array $operations = null): Ui
    {
        $sites = app(Sites::class);
        $settings = app(Settings::class);
        $forms = [];
        foreach (self::actions() as $id => $label) {
            if (($operations !== null && !in_array($id, $operations, true)) || !currentUser()?->can('blitz:' . $id)) {
                continue;
            }
            if ((str_ends_with($id, '-site') && !$sites->isMultiSite())
                || ($id === 'purge' && $settings->cachePurgerType === DummyPurger::class)
                || ($id === 'deploy' && $settings->deployerType === DummyDeployer::class)
            ) {
                continue;
            }

            $field = self::scopeField($id, $sites);
            $nodes = [MarkdownContent::make('blitz-' . $id . '-instructions', t(self::ACTIONS[$id][1], category: 'blitz'))
                ->displayInPane(false)];
            if ($field !== null) {
                $nodes[] = Scope::make($id, [$field]);
            }
            $buttonId = 'blitz-' . $id . '-submit';
            if ($operations === null) {
                $nodes[] = Button::make($buttonId, $label)->submit();
            } else {
                $button = CpButton::make()->label($label)->type('submit')->variant('primary')->attributes(['class' => 'w-full']);
                $nodes[] = TemplateContent::make($buttonId, $button->toHtml())->trusted();
            }

            $form = Form::make('blitz-' . $id, $nodes)->action(action_url('blitz/cache/' . $id));
            if ($operations !== null) {
                $form->gap(Spacing::Medium);
            }
            $forms[$id] = $form;
        }

        $ui = Ui::make();
        if ($operations !== null) {
            $ui->gap(Spacing::Medium);
            $labels = self::actions();
            foreach ($operations as $id) {
                if (isset($forms[$id])) {
                    $ui->add(Group::make('blitz-widget-' . $id, [$forms[$id]])->label($labels[$id])->collapsible());
                }
            }

            return $ui;
        }

        $hasActions = false;
        foreach (['clear', 'flush', 'generate', 'purge', 'deploy', 'refresh'] as $id) {
            $nodes = [];
            if (isset($forms[$id])) {
                $nodes[] = $forms[$id];
            }
            if (in_array($id, ['generate', 'refresh'], true)) {
                $options = [];
                foreach ($forms as $operation => $form) {
                    if (str_starts_with($operation, $id . '-')) {
                        if ($options !== []) {
                            $options[] = Separator::make('blitz-separator-' . $operation);
                        }
                        $options[] = $form;
                    }
                }
                if ($options !== []) {
                    $label = $id === 'generate' ? 'More generation options' : 'More refresh options';
                    $nodes[] = Group::make('blitz-' . $id . '-options', $options)
                        ->label(t($label, category: 'blitz'))->collapsible();
                }
            }
            if ($nodes !== []) {
                if ($hasActions) {
                    $ui->add(Separator::make('blitz-separator-' . $id));
                }
                $hasActions = true;
                foreach ($nodes as $node) {
                    $ui->add($node);
                }
            }
        }

        return $ui;
    }

    /** @return array<string, string> */
    public static function actions(): array
    {
        return array_map(static fn(array $action) => t($action[0], category: 'blitz'), self::ACTIONS);
    }

    private static function scopeField(string $id, Sites $sites): ?Field
    {
        if (str_ends_with($id, '-site')) {
            $options = $sites->getAllSites()->map(fn($site) => [
                'value' => $site->id,
                'label' => $site->getName(),
            ])->values()->all();

            return Field::make(t('Site', category: 'blitz'), Choice::make('siteId')->options($options))->required();
        }

        if (str_ends_with($id, '-urls')) {
            return Field::make(t('URLs', category: 'blitz'), Textarea::make('urls'))->required()
                ->instructions(t('Enter one URL or wildcard pattern per line.', category: 'blitz'));
        }

        if (str_ends_with($id, '-tagged')) {
            $options = array_map(fn(string $tag) => ['value' => $tag, 'label' => $tag], app(PageCache::class)->publicTags());

            return Field::make(t('Tags', category: 'blitz'), Combobox::make('tags')->options($options)
                ->multiple()->showAllOnEmpty())->required();
        }

        return null;
    }
}
