<?php

namespace Litepie\Install\Http\Controllers;

use Litepie\Http\Controllers\PublicController;
use Litepie\Install\Helpers\EnvironmentManager;
use Litepie\Install\Helpers\FinalInstallManager;
use Litepie\Install\Helpers\InstalledFileManager;
use Litepie\Install\Helpers\UserUpdater;
use RachidLaasri\LaravelInstaller\Events\LaravelInstallerFinished;

class FinalController extends PublicController
{
    /**
     * Update installed file and display finished view.
     *
     * @param InstalledFileManager $fileManager
     * @param FinalInstallManager  $finalInstall
     * @param EnvironmentManager   $environment
     * @param UserUpdater          $userUpdater
     *
     * @return \Illuminate\Contracts\View\Factory|\Illuminate\View\View
     */
    public function finish(
        InstalledFileManager $fileManager,
        FinalInstallManager $finalInstall,
        EnvironmentManager $environment,
        UserUpdater $userUpdater
    ) {
        $finalMessages = $finalInstall->runFinal();
        $finalStatusMessage = $fileManager->update();
        $finalEnvFile = $environment->getSanitizedEnvContent();
        $finalUserMsg = $userUpdater->UpdateUsers();

        event(new LaravelInstallerFinished());

        return $this->response
            ->setMetaTitle(trans('install::messages.environment.menu.templateTitle'))
            ->layout('blank')
            ->view('install::finished')
            ->data(compact('finalMessages', 'finalStatusMessage', 'finalEnvFile', 'finalUserMsg'))
            ->output();
    }
}
