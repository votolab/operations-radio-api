<?php

namespace App\Providers;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (! config('app.debug')) {
            return;
        }

        // Mirror SQL traffic into the default log so queries are inspectable while debugging.
        DB::listen(function (QueryExecuted $query): void {
            $bindings = array_map([$this, 'formatBinding'], $query->bindings);
            $sql = Str::replaceArray('?', $bindings, $query->sql);

            Log::debug('SQL executed', [
                'connection' => $query->connectionName,
                'time_ms' => $query->time,
                'sql' => $sql,
            ]);
        });
    }

    /**
     * Ensure bindings are readable inside the SQL log line.
     */
    protected function formatBinding(mixed $binding): string
    {
        if (is_null($binding)) {
            return 'null';
        }

        if ($binding instanceof \DateTimeInterface) {
            return "'{$binding->format('Y-m-d H:i:s')}'";
        }

        if (is_string($binding)) {
            return "'" . addslashes($binding) . "'";
        }

        if (is_bool($binding)) {
            return $binding ? 'true' : 'false';
        }

        return (string) $binding;
    }
}
