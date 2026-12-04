<?php

namespace Intranet\Services\Automation;

use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverExpectedCondition;
use Facebook\WebDriver\WebDriverWait;
use Throwable;

/** Diagnòstic d'accés ITACA amb el Firefox del Selenium compartit. */
class ItacaSessionService
{
    /**
     * Obri ITACA i espera el login i el segon factor sense guardar secrets.
     *
     * @param callable(string): void|null $onStatus
     * @param callable(RemoteWebDriver): void|null $onAuthenticated
     * @return array{status: string, code?: string}
     */
    public function diagnose(string $username, string $password, ?callable $onStatus = null, bool $manual = false, int $inspectSeconds = 0, ?callable $onAuthenticated = null): array
    {
        $driver = null;
        $stage = 'selenium_unavailable';
        try {
            $url = (string) config('services.selenium.url');
            $url = preg_match('#^https?://#', $url) ? $url : 'http://'.$url;
            $driver = RemoteWebDriver::create($url, DesiredCapabilities::firefox(), 10000, 30000);
            $stage = 'navigation_failed';
            $driver->manage()->timeouts()->pageLoadTimeout(45);
            $driver->get((string) config('itaca.url'));
            if (!$manual) {
                $driver->findElement(WebDriverBy::id('form1:j_username'))->sendKeys($username);
                $driver->findElement(WebDriverBy::id('form1:j_password'))->sendKeys($password);
                $driver->findElement(WebDriverBy::cssSelector('input[value="Entrar"]'))->click();
            }
            $stage = 'authentication_timeout';
            if ($onStatus !== null) {
                $onStatus('waiting_for_authentication');
            }
            $seconds = max(1, min(600, (int) config('itaca.login_wait_ms', 300000) / 1000));
            (new WebDriverWait($driver, $seconds, 500))->until(
                WebDriverExpectedCondition::visibilityOfElementLocated(
                    WebDriverBy::xpath("//a[contains(normalize-space(.), 'Gestión')]")
                )
            );
            if ($onAuthenticated !== null) {
                $stage = 'reading_failed';
                $onAuthenticated($driver);
            }
            if ($inspectSeconds > 0) {
                if ($onStatus !== null) {
                    $onStatus('authenticated_inspection');
                }
                $until = microtime(true) + min(1800, $inspectSeconds);
                while (microtime(true) < $until) {
                    $driver->getWindowHandles();
                    usleep(1000000);
                }
            }
            return ['status' => 'ok'];
        } catch (Throwable) {
            return ['status' => 'error', 'code' => $stage];
        } finally {
            if ($driver !== null) {
                try {
                    $driver->quit();
                } catch (Throwable) {
                    // La sessió pot haver sigut tancada des del VNC.
                }
            }
        }
    }
}
