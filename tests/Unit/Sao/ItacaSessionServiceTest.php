<?php

declare(strict_types=1);

namespace Tests\Unit\Sao;

use Facebook\WebDriver\Exception\NoSuchElementException;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\Remote\RemoteWebElement;
use Intranet\Services\Automation\ItacaSessionService;
use Mockery;
use Tests\TestCase;

/** Verifica l'autenticació sense contactar amb el servei real ni guardar contrasenyes. */
class ItacaSessionServiceTest extends TestCase
{
    /**
     * El formulari lleva només el zero addicional i conserva DNI i NIE vàlids.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('identificadorsAcces')]
    public function test_format_usuari_en_el_formulari(string $dni, string $expected): void
    {
        [$service] = $this->sessionDouble('success', $expected);
        $this->assertSame(['status' => 'ok'], $service->diagnose($dni, 'SECRET_LOGIN_PROVA'));
    }

    /** Identificadors ficticis per comprovar el text enviat al navegador. */
    public static function identificadorsAcces(): array
    {
        return [
            'zero addicional' => ['021652470V', '21652470V'],
            'DNI de huit dígits' => ['12345678Z', '12345678Z'],
            'zero propi del DNI' => ['01234567L', '01234567L'],
            'només un zero addicional' => ['001234567L', '01234567L'],
            'NIE X' => ['X0123456A', 'X0123456A'],
            'NIE Y' => ['Y1234567X', 'Y1234567X'],
            'NIE Z' => ['Z1234567R', 'Z1234567R'],
        ];
    }

    /** Emplena DNI i contrasenya automàticament i només llig després d'autenticar-se. */
    public function test_acces_automatic_emplena_credencials_i_executa_lectura(): void
    {
        [$service, $driver] = $this->sessionDouble('success');
        $called = false;
        $result = $service->diagnose('12345678Z', 'SECRET_LOGIN_PROVA', null, false, 0,
            function ($authenticated) use ($driver, &$called): void {
                $this->assertSame($driver, $authenticated);
                $called = true;
            });
        $this->assertTrue($called);
        $this->assertSame(['status' => 'ok'], $result);
    }

    /** El rebuig de credencials atura la lectura i retorna només un codi sanejat. */
    public function test_credencials_rebutjades_no_executen_lectura(): void
    {
        [$service] = $this->sessionDouble('rejected');
        $result = $service->diagnose('12345678Z', 'SECRET_LOGIN_PROVA', null, false, 0,
            fn () => $this->fail('No s’ha de llegir sense autenticar-se.'));
        $this->assertSame('error', $result['status']);
        $this->assertSame('authentication_rejected', $result['code']);
        $this->assertIsInt($result['diagnostic']['duration_ms']);
        $this->assertStringNotContainsString('SECRET_LOGIN_PROVA', json_encode($result));
    }

    /** Una verificació addicional visible es notifica sense obrir un flux manual web. */
    public function test_verificacio_addicional_no_es_dona_per_login_valid(): void
    {
        [$service] = $this->sessionDouble('otp');
        $result = $service->diagnose('12345678Z', 'SECRET_LOGIN_PROVA', null, false, 0,
            fn () => $this->fail('No s’ha de llegir sense completar l’accés.'));
        $this->assertSame('error', $result['status']);
        $this->assertSame('authentication_additional_verification', $result['code']);
        $this->assertIsInt($result['diagnostic']['duration_ms']);
    }

    /** Les fallades de selectors no exposen l'excepció ni els arguments secrets. */
    public function test_formulari_inexistent_retornar_error_sense_secret(): void
    {
        [$service] = $this->sessionDouble('missing');
        $result = $service->diagnose('12345678Z', 'SECRET_LOGIN_PROVA');
        $this->assertSame('error', $result['status']);
        $this->assertSame('authentication_form_missing', $result['code']);
        $this->assertIsInt($result['diagnostic']['duration_ms']);
        $this->assertStringNotContainsString('SECRET_LOGIN_PROVA', json_encode($result));
    }

    /** El diagnòstic manual CLI conserva el seu mode sense emplenar credencials. */
    public function test_diagnostic_manual_no_envia_contrasenya(): void
    {
        [$service] = $this->sessionDouble('manual');
        $this->assertSame(['status' => 'ok'], $service->diagnose('manual', '', null, true));
    }

    /** L'espera automàtica és curta encara que la configuració manual siga de cinc minuts. */
    public function test_timeout_automatic_amb_formulari_visible_no_acusa_credencials(): void
    {
        config(['itaca.login_wait_ms' => 300000, 'itaca.automatic_login_wait_seconds' => 900]);
        [$service] = $this->sessionDouble('form_timeout');
        $result = $service->diagnose('12345678Z', 'SECRET_LOGIN_PROVA', null, false, 0,
            fn () => $this->fail('Sense autenticació no es pot llegir.'));
        $this->assertSame('authentication_form_still_visible', $result['code']);
        $this->assertTrue($result['diagnostic']['form_visible']);
        $this->assertFalse($result['diagnostic']['authenticated_menu_visible']);
        $this->assertFalse($result['diagnostic']['error_visible']);
        $this->assertFalse($result['diagnostic']['challenge_visible']);
        $this->assertStringNotContainsString('SECRET_LOGIN_PROVA', json_encode($result));
    }

    /** Una pantalla sense controls coneguts no es considera un accés correcte. */
    public function test_timeout_en_pantalla_desconeguda_no_executa_lectura(): void
    {
        [$service] = $this->sessionDouble('unknown_timeout');
        $result = $service->diagnose('12345678Z', 'SECRET_LOGIN_PROVA', null, false, 0,
            fn () => $this->fail('Una pantalla desconeguda no és autenticació.'));
        $this->assertSame('authentication_screen_unrecognized', $result['code']);
        $this->assertFalse($result['diagnostic']['form_visible']);
        $this->assertSame(['form_visible', 'authenticated_menu_visible', 'error_visible', 'challenge_visible', 'duration_ms'], array_keys($result['diagnostic']));
    }

    /** El mode manual conserva la configuració prèvia independent del límit automàtic. */
    public function test_espera_manual_conserva_el_seu_limit(): void
    {
        config(['itaca.login_wait_ms' => 300000, 'itaca.automatic_login_wait_seconds' => 1]);
        [$service, $driver] = $this->sessionDouble('manual');
        $service->shouldReceive('waitForAuthentication')->once()->with($driver, 300, Mockery::type('callable'))
            ->andReturnUsing(fn ($driver, $seconds, $condition) => $condition($driver));
        $this->assertSame(['status' => 'ok'], $service->diagnose('manual', '', null, true));
    }

    /** Prepara un navegador simulat amb resultat d'accés conegut. */
    private function sessionDouble(string $outcome, string $expectedUsername = '12345678Z'): array
    {
        $driver = Mockery::mock(RemoteWebDriver::class);
        $options = Mockery::mock();
        $options->shouldReceive('timeouts')->once()->andReturnSelf();
        $options->shouldReceive('pageLoadTimeout')->with(45)->once()->andReturnSelf();
        $driver->shouldReceive('manage')->once()->andReturn($options);
        $driver->shouldReceive('get')->once()->with(config('itaca.url'))->andReturnSelf();
        $driver->shouldReceive('quit')->once();
        $username = Mockery::mock(RemoteWebElement::class);
        $password = Mockery::mock(RemoteWebElement::class);
        $button = Mockery::mock(RemoteWebElement::class);
        if ($outcome !== 'manual' && $outcome !== 'missing') {
            $username->shouldReceive('sendKeys')->once()->with($expectedUsername)->andReturnSelf();
            $password->shouldReceive('sendKeys')->once()->with('SECRET_LOGIN_PROVA')->andReturnSelf();
            $button->shouldReceive('click')->once();
        }
        $gestion = Mockery::mock(RemoteWebElement::class);
        $gestion->shouldReceive('isDisplayed')->andReturn(in_array($outcome, ['success', 'manual'], true));
        $driver->shouldReceive('findElement')->andReturnUsing(function ($by) use ($outcome, $username, $password, $button, $gestion) {
            return match ($by->getValue()) {
                'form1:j_username' => $outcome === 'missing' ? throw new NoSuchElementException('SECRET_LOGIN_PROVA') : $username,
                'form1:j_password' => $password,
                'input[value="Entrar"]' => $button,
                default => $gestion,
            };
        });
        $problem = Mockery::mock(RemoteWebElement::class);
        $problem->shouldReceive('isDisplayed')->andReturn(true);
        $driver->shouldReceive('findElements')->andReturnUsing(function ($by) use ($outcome, $problem): array {
            $selector = $by->getValue();
            $visible = (str_contains($selector, 'one-time-code') && $outcome === 'otp')
                || (str_contains($selector, '.ui-messages-error') && $outcome === 'rejected')
                || (str_contains($selector, 'form1:j_username') && $outcome === 'form_timeout');
            return $visible ? [$problem] : [];
        });
        $service = Mockery::mock(ItacaSessionService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('createDriver')->once()->andReturn($driver);
        if (in_array($outcome, ['form_timeout', 'unknown_timeout'], true)) {
            $service->shouldReceive('waitForAuthentication')->once()->with($driver, 45, Mockery::type('callable'))
                ->andReturnUsing(function ($driver, $seconds, $condition): void {
                    $this->assertFalse($condition($driver));
                    throw new \Facebook\WebDriver\Exception\TimeoutException('SECRET_LOGIN_PROVA');
                });
        }
        return [$service, $driver];
    }
}
