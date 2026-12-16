<?php

declare(strict_types=1);

namespace Intranet\Services\Automation;

use Facebook\WebDriver\Exception\NoSuchElementException;
use Facebook\WebDriver\Exception\TimeoutException;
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
     * Autentica sense el zero addicional del DNI i executa la lectura; conserva el mode manual CLI.
     *
     * @param callable(string): void|null $onStatus
     * @param callable(RemoteWebDriver): void|null $onAuthenticated
     * @return array{status: string, code?: string, diagnostic?: array<string, bool|int|null>}
     */
    public function diagnose(string $username, #[\SensitiveParameter] string $password, ?callable $onStatus = null, bool $manual = false, int $inspectSeconds = 0, ?callable $onAuthenticated = null): array
    {
        $started = microtime(true);
        $observations = ['form_visible' => null, 'authenticated_menu_visible' => null,
            'error_visible' => null, 'challenge_visible' => null];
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
                    $username = preg_replace('/^0(?=\d{8}[A-Za-z]$)/', '', $username) ?? $username;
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
            $seconds = $manual
                ? max(1, min(600, (int) config('itaca.login_wait_ms', 300000) / 1000))
                : max(1, min(45, (int) config('itaca.automatic_login_wait_seconds', 45)));
            try {
                $this->waitForAuthentication($driver, (int) $seconds, function ($driver) use ($manual, $authenticated, &$failure, &$observations) {
                    try {
                        if ($authenticated($driver)) {
                            $observations['authenticated_menu_visible'] = true;
                            return true;
                        }
                    } catch (NoSuchElementException) {
                        // Encara no s'ha arribat a la pantalla autenticada.
                    }
                    $observations['authenticated_menu_visible'] = false;
                    if (!$manual) {
                        $observations['form_visible'] = $this->hasVisible($driver, 'input[id="form1:j_username"],input[id="form1:j_password"]');
                        $observations['challenge_visible'] = $this->hasVisible($driver, 'input[autocomplete="one-time-code"],input[name*="otp"],input[id*="otp"],iframe[src*="recaptcha"],iframe[src*="hcaptcha"]');
                        $observations['error_visible'] = $this->hasVisible($driver, '.ui-messages-error,.ui-message-error,.rich-messages-error,.rich-message-error,.alert-danger,[role="alert"][aria-live="assertive"]');
                        $failure = $observations['challenge_visible'] ? 'authentication_additional_verification'
                            : ($observations['error_visible'] ? 'authentication_rejected' : null);
                    }
                    return $failure !== null;
                });
            } catch (TimeoutException $exception) {
                if (!$manual) {
                    $stage = match ($observations['form_visible']) {
                        true => 'authentication_form_still_visible',
                        false => 'authentication_screen_unrecognized',
                        default => 'authentication_timeout',
                    };
                }
                throw $exception;
            }
            if ($failure !== null) {
                return $this->failure($failure, $observations, $started);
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
            return $this->failure($stage, $observations, $started);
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

    /** Espera amb límit explícit; la frontera permet simular timeouts sense esperes reals. */
    protected function waitForAuthentication(RemoteWebDriver $driver, int $seconds, callable $condition): void
    {
        (new WebDriverWait($driver, $seconds, 500))->until($condition);
    }

    /** Consulta només la visibilitat dels controls, sense llegir valors ni text del proveïdor. */
    private function hasVisible(RemoteWebDriver $driver, string $selector): bool
    {
        foreach ($driver->findElements(WebDriverBy::cssSelector($selector)) as $element) {
            if ($element->isDisplayed()) {
                return true;
            }
        }
        return false;
    }

    /** Retorna únicament observacions permeses i duració, sense excepcions ni contingut de pantalla. */
    private function failure(string $code, array $observations, float $started): array
    {
        return ['status' => 'error', 'code' => $code, 'diagnostic' => $observations + [
            'duration_ms' => max(0, (int) round((microtime(true) - $started) * 1000)),
        ]];
    }
}
