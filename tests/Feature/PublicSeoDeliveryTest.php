<?php

namespace Tests\Feature;

use Tests\TestCase;

class PublicSeoDeliveryTest extends TestCase
{
    public function test_static_robot_delivery_cannot_bypass_the_protected_route_policy(): void
    {
        config(['app.site_url' => 'https://petsmartinn.com']);
        $response = $this->get('/robots.txt')->assertOk();
        $this->assertSame($response->getContent(), file_get_contents(public_path('robots.txt')));
        foreach (['/admin', '/api/', '/go/', '/release-preview', '/research/', '/debug/', '/internal/', '/recovery/'] as $path) {
            $response->assertSee('Disallow: '.$path, false);
        }
        $response->assertSee('Sitemap: https://petsmartinn.com/sitemap.xml', false);
    }
}
