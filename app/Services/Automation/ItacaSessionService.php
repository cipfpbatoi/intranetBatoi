<?php

declare(strict_types=1);

namespace Intranet\Services\Automation;

use Facebook\WebDriver\Exception\NoSuchElementException;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverExpectedCondition;
use Facebook\WebDriver\WebDriverWait;
use Throwable;

/** Accés automàtic o diagnòstic manual d'ITACA, sense persistir secrets ni sessions. */
class ItacaSessionService
{
    /**
     * Autentica i executa la lectura; el mode manual es conserva per als diagnòstics CLI.
     *
     * @param callable(string): void|null $onStatus
     * @param callable(RemoteWebDriver): void|null $onAuthenticated
     * @return array{status: string, code?: string}
     */
    public function diagnose(string $username, #[\SensitiveParameter] string $password, ?callable $onStatus = null, bool $manual = false, int $inspectSeconds = 0, ?callable $onAuthenticated = null): array
    {
        $driver = null;
        $stage = 'selenium_unavailable';
        try {
            $driver = $this->createDriver();
            $stage = 'navigation_failed';
            $driver->manage()->timeouts()->pageLoadTimeout(45);
            $driver->get((string) config('itaca.url'));
            if (!$manual) {
                $stage = 'authentication_form_missing';
                try {
                    $driver->findElement(WebDriverBy::id('form1:j_username'))->sendKeys($username);
                    $driver->findElement(WebDriverBy::id('form1:j_password'))->sendKeys($password);
                    $driver->findElement(WebDriverBy::cssSelector('input[value="Entrar"]'))->click();
                } finally {
                    $password = '';
                }
            }
            $password = '';
            $stage = 'authentication_timeout';
            if ($onStatus !== null) {
                $onStatus('waiting_for_authentication');
            }
            $failure = null;
            $visible = WebDriverExpectedCondition::visibilityOfElementLocated(
                WebDriverBy::xpath("//a[contains(normalize-space(.), 'Gestión')]")
            );
            $authenticated = $visible->getApply();
            $seconds = max(1, min(600, (int) config('itaca.login_wait_ms', 300000) / 1000));
            (new WebDriverWait($driver, $seconds, 500))->until(function ($driver) use ($manual, $authenticated, &$failure) {
                try {
                    if ($authenticated($driver)) {
                        return true;
                    }
                } catch (NoSuchElementException) {
                    // Encara no s'ha arribat a la pantalla autenticada.
                }
                if (!$manual) {
                    $failure = $this->authenticationProblem($driver);
                }
                return $failure !== null;
            });
            if ($failure !== null) {
                return ['status' => 'error', 'code' => $failure];
            }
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
            $password = '';
            if ($driver !== null) {
                try {
                    $driver->quit();
                } catch (Throwable) {
                    // El navegador pot haver-se tancat després d'una fallada externa.
                }
            }
        }
    }

    /** Crea el navegador compartit; permet provar l'accés sense contactar amb ITACA. */
    protected function createDriver(): RemoteWebDriver
    {
        $url = (string) config('services.selenium.url');
        $url = preg_match('#^https?://#', $url) ? $url : 'http://'.$url;
        return RemoteWebDriver::create($url, DesiredCapabilities::firefox(), 10000, 30000);
    }

    /** Detecta errors visibles o un pas addicional sense llegir ni registrar dades del formulari. */
    private function authenticationProblem(RemoteWebDriver $driver): ?string
    {
        foreach ([
            'authentication_additional_verification' => 'input[autocomplete="one-time-code"],input[name*="otp"],input[id*="otp"],iframe[src*="recaptcha"],iframe[src*="hcaptcha"]',
            'authentication_rejected' => '.ui-messages-error,.ui-message-error,.alert-danger,[role="alert"][aria-live="assertive"]',
        ] as $code => $selector) {
            foreach ($driver->findElements(WebDriverBy::cssSelector($selector)) as $element) {
                if ($element->isDisplayed()) {
                    return $code;
                }
            }
        }
        return null;
    }
}
