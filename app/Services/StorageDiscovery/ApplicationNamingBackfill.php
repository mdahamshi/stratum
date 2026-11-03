<?php

namespace App\Services\StorageDiscovery;

use App\Models\Server;

class ApplicationNamingBackfill
{
    public function run(): void
    {
        Server::query()
            ->with('applications')
            ->orderBy('id')
            ->chunkById(100, function ($servers): void {
                foreach ($servers as $server) {
                    $applications = $server->applications;

                    $facts = ApplicationNaming::factsFor($applications);
                    $resolved = ApplicationNaming::resolve($server->getKey(), $facts);
                    $labels = $resolved['labels'];

                    foreach ($applications as $application) {
                        $label = $labels[(string) $application->container_name] ?? null;

                        if (is_string($label) && $label !== '') {
                            $application->name = $label;
                            $application->save();
                        }
                    }
                }
            });
    }
}
