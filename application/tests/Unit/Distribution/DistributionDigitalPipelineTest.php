<?php

namespace Tests\Unit\Distribution;

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DistributionController;
use ReflectionMethod;
use Tests\TestCase;
use ZipArchive;

class DistributionDigitalPipelineTest extends TestCase
{
    public function test_distribution_oauth_lifecycle_routes_are_registered(): void
    {
        foreach (['install' => ['installDistribution', '30'], 'off' => ['offDistribution', '60']] as $event => [$handler, $limit]) {
            $route = app('router')->getRoutes()->getByName('amocrm.distribution.'.$event);
            $this->assertNotNull($route);
            $this->assertSame('api/amocrm/'.$event.'/distribution', $route->uri());
            $this->assertSame(AuthController::class.'@'.$handler, $route->getActionName());
            $this->assertContains('GET', $route->methods());
            $this->assertContains('POST', $route->methods());
            $this->assertContains('throttle:'.$limit.',1', $route->middleware());
        }

        $this->assertSame('/api/amocrm/install/distribution', parse_url(
            (string) config('services.amocrm.widgets.distribution.redirect_uri'),
            PHP_URL_PATH,
        ));
    }

    public function test_public_archive_exposes_the_manager_toggle_at_the_end_of_the_menu(): void
    {
        $directory = public_path('amocrm/distribution');
        $archive = new ZipArchive();
        $this->assertTrue($archive->open($directory.'/widget.zip', ZipArchive::RDONLY));
        try {
            $manifest = json_decode($archive->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            $locale = json_decode($archive->getFromName('i18n/ru.json'), true, flags: JSON_THROW_ON_ERROR);
            $menu = $manifest['left_menu']['clever_distribution'];
            $this->assertContains('everywhere', $manifest['locations']);
            $this->assertContains('widget_page', $manifest['locations']);
            $this->assertArrayNotHasKey('sort', $menu);
            $this->assertSame('Распределение', data_get($locale, $menu['title']));
            $script = $archive->getFromName('script.js');
            $this->assertStringContainsString("document.addEventListener('mousedown', menuMouseDownHandler, true)", $script);
            $this->assertStringContainsString("document.addEventListener('click', menuClickHandler, true)", $script);
            $this->assertStringContainsString('event.preventDefault()', $script);
            $this->assertStringContainsString("authorizedRequest('PUT', 'availability'", $script);
            $this->assertStringContainsString('clever-distribution-menu-toggle--inactive', $script);
            $this->assertStringContainsString('function loadMenuStatus()', $script);
            $this->assertStringNotContainsString('renderAvailabilityPage', $script);
            foreach (['manifest.json', 'script.js', 'i18n/ru.json', $menu['icon']] as $file) {
                $this->assertSame(file_get_contents($directory.'/'.$file), $archive->getFromName($file), $file);
            }
            for ($i = 0; $i < $archive->numFiles; $i++) {
                $name = $archive->getNameIndex($i);
                if (preg_match('/\.(?:svg|png|jpe?g|gif|webp)$/i', $name)) {
                    $this->assertMatchesRegularExpression('/\A[0-9A-Za-z_]+\z/', pathinfo($name, PATHINFO_FILENAME), $name);
                }
            }
        } finally {
            $archive->close();
        }
    }

    public function test_widget_exposes_distribution_template_selector_in_digital_pipeline(): void
    {
        $manifest = json_decode(
            file_get_contents(public_path('amocrm/distribution/manifest.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $translations = json_decode(
            file_get_contents(public_path('amocrm/distribution/i18n/ru.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $script = file_get_contents(public_path('amocrm/distribution/script.js'));

        $this->assertContains('digital_pipeline', $manifest['locations']);
        $this->assertSame(
            'https://app.clevercrm.pro/api/amocrm/distribution/digital-pipeline',
            $manifest['dp']['webhook_url'],
        );
        $this->assertTrue($manifest['dp']['settings']['queue_uuid']['required']);
        $this->assertSame('Шаблон распределения', $translations['dp']['queue_uuid']);
        $this->assertStringContainsString('callbacks = {', $script);
        $this->assertStringContainsString('dpSettings: function ()', $script);
        $this->assertTrue($manifest['dp']['settings']['queue_token']['required']);
        $this->assertStringContainsString("authorizedRequest('GET', 'queues'", $script);
    }

    public function test_official_amo_crm_digital_pipeline_payload_resolves_lead_and_template(): void
    {
        $payload = [
            'event' => [
                'type' => 14,
                'type_code' => 'lead_status_changed',
                'data' => [
                    'id' => 28020141,
                    'element_type' => 2,
                    'status_id' => 74275450,
                    'pipeline_id' => 92532,
                ],
            ],
            'action' => [
                'settings' => [
                    'widget' => [
                        'settings' => [
                            'queue_uuid' => '9d613971-6f16-45b8-9286-96ce791f75bc',
                        ],
                    ],
                ],
            ],
            'subdomain' => 'example',
            'account_id' => 123456,
        ];

        $controller = new DistributionController();

        $this->assertSame(
            28020141,
            (new ReflectionMethod($controller, 'resolveLeadId'))->invoke($controller, $payload),
        );
        $this->assertSame(
            '9d613971-6f16-45b8-9286-96ce791f75bc',
            (new ReflectionMethod($controller, 'extractQueue'))->invoke($controller, $payload),
        );
    }

    public function test_template_list_uses_saved_names_and_stable_ids(): void
    {
        $controller = new DistributionController();
        $templates = (new ReflectionMethod($controller, 'distributionQueues'))->invoke(
            $controller,
            json_encode([
                [
                    'queue_uuid' => 'main-template',
                    'name' => 'Основное распределение',
                ],
                [
                    'queue_uuid' => 'repeat-template',
                    'name' => 'Повторные продажи',
                ],
            ], JSON_UNESCAPED_UNICODE),
        );

        $this->assertSame([
            ['id' => 'main-template', 'name' => 'Основное распределение'],
            ['id' => 'repeat-template', 'name' => 'Повторные продажи'],
        ], $templates);
    }
}
