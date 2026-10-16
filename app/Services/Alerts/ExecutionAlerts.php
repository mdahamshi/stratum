<?php

namespace App\Services\Alerts;

use App\Enums\AlertType;
use App\Models\Alert;
use App\Services\Backup\ResticJsonParser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class ExecutionAlerts
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function failure(AlertType $type, Model $run, string $message, array $context = []): ?Alert
    {
        try {
            $server = $this->resolveServer($run);

            if ($server === null) {
                return null;
            }

            $dedupKey = $this->dedupKey($type, $server, $run);

            if ($this->isDeduped($server, $dedupKey)) {
                return null;
            }

            $alertMessage = trim($message).' #'.$run->getKey();

            $alertContext = array_merge([
                'run_id' => $run->getKey(),
                'run_class' => get_class($run),
            ], $this->sanitize($context));

            return $this->persist([
                'server_id' => $server->getKey(),
                'alert_type' => $type,
                'storage_item_id' => null,
                'message' => $alertMessage,
                'context' => $alertContext,
                'dedup_key' => $dedupKey,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to create execution alert', [
                'alert_type' => $type->value,
                'run_class' => get_class($run),
                'run_id' => $run->getKey(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function completion(Model $run, string $message, array $context = []): ?Alert
    {
        return $this->failure(AlertType::RESTORE_COMPLETED, $run, $message, $context);
    }

    /**
     * Truncate and redact caller-supplied context strings so no raw remote
     * output (and no embedded credential) is ever persisted on an alert.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function sanitize(array $context): array
    {
        $sanitized = [];

        foreach ($context as $key => $value) {
            $sanitized[$key] = is_string($value) ? ResticJsonParser::tailErrorOutput($value) : $value;
        }

        return $sanitized;
    }

    /**
     * The persistence boundary. Kept as its own method so a failing store can
     * be exercised without breaking the surrounding run.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function persist(array $attributes): Alert
    {
        return Alert::create($attributes);
    }

    protected function dedupKey(AlertType $type, Model $server, Model $run): string
    {
        return sprintf('%s:%s:%s:%s', $type->value, $server->getKey(), get_class($run), $run->getKey());
    }

    protected function isDeduped(Model $server, string $dedupKey): bool
    {
        return Alert::query()
            ->where('server_id', $server->getKey())
            ->where('dedup_key', $dedupKey)
            ->exists();
    }

    protected function resolveServer(Model $run): ?Model
    {
        if (! method_exists($run, 'server')) {
            return null;
        }

        try {
            $server = $run->server()->first();
        } catch (\Throwable) {
            return null;
        }

        return $server instanceof Model ? $server : null;
    }
}
