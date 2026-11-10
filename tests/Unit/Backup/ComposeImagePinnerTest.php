<?php

use App\Services\Backup\ComposeImagePinner;
use Tests\TestCase;

uses(TestCase::class);

describe('ComposeImagePinner', function () {
    it('pins image for a matching service with @sha256: digest', function () {
        $yaml = "version: '3'\nservices:\n  app:\n    image: nginx\n  db:\n    image: postgres\n";

        $serviceReferences = [
            'app' => 'nginx@sha256:abc123def456',
        ];

        $pinner = new ComposeImagePinner;
        $result = $pinner->pin($yaml, $serviceReferences);

        // Output uses inline style: app: { image: 'nginx@sha256:abc123def456' }
        expect($result)->toContain('nginx@sha256:abc123def456')
            ->and($result)->toContain('postgres');
    });

    it('leaves YAML unchanged when reference does not contain @sha256:', function () {
        $yaml = "version: '3'\nservices:\n  app:\n    image: nginx\n";

        $serviceReferences = [
            'app' => 'nginx:latest', // no @sha256:
        ];

        $pinner = new ComposeImagePinner;
        $result = $pinner->pin($yaml, $serviceReferences);

        expect($result)->toBe($yaml);
    });

    it('leaves YAML unchanged when service is missing from references', function () {
        $yaml = "version: '3'\nservices:\n  app:\n    image: nginx\n  db:\n    image: postgres\n";

        $serviceReferences = [
            'app' => 'nginx@sha256:abc123def456',
            // 'db' is missing
        ];

        $pinner = new ComposeImagePinner;
        $result = $pinner->pin($yaml, $serviceReferences);

        expect($result)->toContain('nginx@sha256:abc123def456')
            ->and($result)->toContain('postgres');
    });

    it('returns input byte-identical when YAML is unparseable', function () {
        $yaml = 'not valid yaml: [';

        $serviceReferences = [
            'app' => 'nginx@sha256:abc123def456',
        ];

        $pinner = new ComposeImagePinner;
        $result = $pinner->pin($yaml, $serviceReferences);

        expect($result)->toBe($yaml);
    });
});
