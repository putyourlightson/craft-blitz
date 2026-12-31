<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\controllers;

use Craft;
use craft\helpers\Json;
use craft\web\Controller;
use craft\web\View;
use putyourlightson\blitz\Blitz;
use putyourlightson\blitz\enums\HeaderEnum;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class IncludeController extends Controller
{
    /**
     * @inheritdoc
     */
    protected int|bool|array $allowAnonymous = true;

    /**
     * Returns a rendered template using the cached include action.
     * This is necessary for detecting SSI requests and will only be hit when
     * no cached include exists.
     */
    public function actionCached(): Response
    {
        return $this->getRenderedTemplate(true);
    }

    /**
     * Returns a dynamically rendered template.
     */
    public function actionDynamic(): Response
    {
        return $this->getRenderedTemplate();
    }

    /**
     * Returns a rendered template.
     */
    public function getRenderedTemplate(bool $cacheable = false): Response
    {
        $index = Craft::$app->getRequest()->getRequiredParam('index');
        $cacheRequest = Blitz::$plugin->cacheRequest;
        $include = is_string($index) ? $cacheRequest->getIncludeByIndex($index, $cacheable) : null;

        if ($include === null) {
            throw new BadRequestHttpException('Request contained an invalid param.');
        }

        $template = $include->template;

        if (!Craft::$app->getView()->resolveTemplate($template, View::TEMPLATE_MODE_SITE)) {
            throw new NotFoundHttpException('Template not found: ' . $template);
        }

        Craft::$app->getSites()->setCurrentSite($include->siteId);
        $params = Json::decodeIfJson($include->params);
        $output = Craft::$app->getView()->renderPageTemplate($template, $params, View::TEMPLATE_MODE_SITE);

        $response = $this->asRaw($output);
        if (!$cacheable) {
            $response->getHeaders()->set(HeaderEnum::CACHE_CONTROL, 'no-store');
        }
        $cacheRequest->registerIncludeResponse($response, $include);

        return $response;
    }
}
