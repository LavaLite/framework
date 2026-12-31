<?php

namespace Litepie\Install\Middleware;

use Closure;

class canUpdate
{
    use \Litepie\Install\Helpers\MigrationsHelper;

    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure                 $next
     *
     * @return mixed
     */
    public function handle($request, Closure $next, ?string $stage = null)
    {
        $updateEnabled = filter_var(config('installer.updaterEnabled', false), FILTER_VALIDATE_BOOLEAN);
        switch ($updateEnabled) {
            case true:
                $canInstall = new canInstall();

                // if the application has not been installed,
                // redirect to the installer (when enabled) or abort
                if (!$canInstall->alreadyInstalled()) {
                    if (!$canInstall->isEnabled()) {
                        abort(404);
                    }

                    return redirect()->route('LaravelInstaller::welcome');
                }

                if (!$canInstall->isAuthorized($request)) {
                    abort(403, 'Unauthorized updater access.');
                }

                if ($stage !== 'final' && $this->alreadyUpdated()) {
                    abort(404);
                }
                break;

            case false:
            default:
                abort(404);
                break;
        }

        return $next($request);
    }

    /**
     * If application is already updated.
     *
     * @return bool
     */
    public function alreadyUpdated()
    {
        $migrations = $this->getMigrations();
        $dbMigrations = $this->getExecutedMigrations();

        // If the count of migrations and dbMigrations is equal,
        // then the update as already been updated.
        if (count($migrations) == count($dbMigrations)) {
            return true;
        }

        // Continue, the app needs an update
        return false;
    }
}
