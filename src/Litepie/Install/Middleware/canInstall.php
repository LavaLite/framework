<?php

namespace Litepie\Install\Middleware;

use Closure;

class canInstall
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure                 $next
     * @param Redirector               $redirect
     *
     * @return mixed
     * @return \Illuminate\Http\RedirectResponse
     */
    public function handle($request, Closure $next)
    {
        if (!$this->isEnabled()) {
            abort(404);
        }

        if ($this->alreadyInstalled()) {
            $installedRedirect = config('installer.installedAlreadyAction');

            switch ($installedRedirect) {
                case 'route':
                    $routeName = config('installer.installed.redirectOptions.route.name');
                    $data = config('installer.installed.redirectOptions.route.message');

                    return redirect()->route($routeName)->with(['data' => $data]);
                    break;

                case 'abort':
                    abort(config('installer.installed.redirectOptions.abort.type'));
                    break;

                case 'dump':
                    $dump = config('installer.installed.redirectOptions.dump.data');
                    break;

                case '404':
                case 'default':
                default:
                    abort(404);
                    break;
            }
        }

        if (!$this->isAuthorized($request)) {
            abort(403, 'Unauthorized installer access.');
        }

        return $next($request);
    }

    /**
     * Check whether the web installer is explicitly enabled.
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        return filter_var(config('installer.enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Verify that the request carries a valid installer access token.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return bool
     */
    public function isAuthorized($request): bool
    {
        $expectedToken = (string) config('installer.access_token', '');

        if ($expectedToken === '') {
            return false;
        }

        $providedToken = $request->header('X-Installer-Token')
            ?? $request->input('installer_token');

        $expectedHash = hash('sha256', $expectedToken);

        if (is_string($providedToken) && $providedToken !== '' && hash_equals($expectedToken, $providedToken)) {
            if (method_exists($request, 'hasSession') && $request->hasSession()) {
                $request->session()->put('installer_authorized_token', $expectedHash);
            }

            return true;
        }

        if (method_exists($request, 'hasSession') && $request->hasSession()) {
            $sessionHash = $request->session()->get('installer_authorized_token');

            if (is_string($sessionHash) && hash_equals($expectedHash, $sessionHash)) {
                return true;
            }
        }

        return false;
    }

    /**
     * If application is already installed.
     *
     * @return bool
     */
    public function alreadyInstalled()
    {
        return file_exists(storage_path('installed'));
    }
}
