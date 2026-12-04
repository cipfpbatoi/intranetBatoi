<?php

namespace Intranet\Http\Controllers;

use Intranet\Application\Expediente\ExpedienteService;
use Intranet\Http\Controllers\Core\ModalController;


use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Intranet\UI\Botones\BotonImg;
use Intranet\Entities\Expediente;
use Intranet\Http\Requests\ExpedienteRequest;
use Intranet\Presentation\Crud\ExpedienteCrudSchema;
use Intranet\Http\Traits\Autorizacion;
use Intranet\Http\Traits\Core\Imprimir;
use Intranet\Http\Traits\Core\DropZone;
use Intranet\Exceptions\NotFoundDomainException;
use Intranet\Services\General\GestorService;
use Intranet\Services\General\StateService;
use Intranet\Services\School\ExpedienteWorkflowService;
use Intranet\Services\UI\AppAlert as Alert;


/**
 * Gestió d'expedients amb rebuig dels reenviaments des d'estats ja tramitats.
 * @package Intranet\Http\Controllers
 */
class ExpedienteController extends ModalController
{
    private ?ExpedienteService $expedienteService = null;

    use Imprimir,DropZone,
        Autorizacion;

    /**
     * @var array
     */
    protected $gridFields = ExpedienteCrudSchema::GRID_FIELDS;
    /**
     * @var string
     */
    protected $model = 'Expediente';
    protected $profile = false;
    protected $formFields = ExpedienteCrudSchema::FORM_FIELDS;

    public function __construct(?ExpedienteService $expedienteService = null)
    {
        parent::__construct();
        $this->expedienteService = $expedienteService;
    }

    private function expedients(): ExpedienteService
    {
        if ($this->expedienteService === null) {
            $this->expedienteService = app(ExpedienteService::class);
        }

        return $this->expedienteService;
    }

    public function store(ExpedienteRequest $request)
    {
        $this->authorize('create', Expediente::class);
        $this->expedients()->createFromRequest($request);
        return $this->redirect();
    }


    public function update(ExpedienteRequest $request, $id)
    {
        $this->authorize('update', $this->expedients()->findOrFail($id));
        $this->expedients()->updateFromRequest($id, $request);
        return $this->redirect();
    }



    /**
     *
     */
    protected function iniBotones()
    {
        $this->panel->setBotonera(['create']);
        $this->panel->setBoton('grid', new BotonImg('expediente.pdf', ['where' => ['estado', '==', '2']]));
        $this->panel->setBoton('grid', new BotonImg('expediente.delete', ['where' => ['estado', '<', '2']]));
        $this->panel->setBoton('grid', new BotonImg('expediente.edit', ['where' => ['estado', '<', '2']]));
        $this->panel->setBoton('grid', new BotonImg('expediente.show', ['where' => ['estado', '>', '2']]));
        $this->panel->setBoton('grid', new BotonImg('expediente.link', ['where' => ['annexo','!=',0]]));
        $this->panel->setBoton('grid', new BotonImg('expediente.init', ['where' => ['estado', '==', '0','esInforme','==','0']]));
        $this->panel->setBoton('grid', new BotonImg('expediente.pdf', ['where' => ['esInforme', '==', 1]]));
    }

    //inicializat a init (normalment 1)

    /**
     * @param $id
     * @return \Illuminate\Http\RedirectResponse
     * @throws \Intranet\Exceptions\NotFoundDomainException
     */
    protected function init($id)
    {
        $this->authorize('update', $this->expedients()->findOrFail($id));
        if (!app(ExpedienteWorkflowService::class)->init($id)) {
            Alert::warning('Este expedient ja s’ha enviat o tramitat. No es pot reenviar.');
        }

        return back();
    }

    protected function createWithDefaultValues($default = [])
    {
        return new Expediente(['idProfesor'=>AuthUser()->dni]);
    }

    /**
     * @param $id
     * @return \Illuminate\Http\RedirectResponse
     * @throws \Intranet\Exceptions\NotFoundDomainException
     */
    protected function pasaOrientacion($id)
    {
        $this->authorize('update', $this->expedients()->findOrFail($id));
        if (!app(ExpedienteWorkflowService::class)->passToOrientation($id)) {
            throw new NotFoundDomainException('Expedient no trobat.', ['expediente_id' => $id]);
        }

        return back();
    }

    /**
     * @param $id
     * @param Request $request
     * @return \Illuminate\Http\RedirectResponse
     * @throws \Intranet\Exceptions\NotFoundDomainException
     */
    protected function assigna($id,Request $request){
        $this->authorize('update', $this->expedients()->findOrFail($id));
        if (!app(ExpedienteWorkflowService::class)->assignCompanion($id, $request->idAcompanyant)) {
            throw new NotFoundDomainException('Expedient no trobat.', ['expediente_id' => $id]);
        }

        return back();
    }

    /**
     * @param $id
     * @return mixed
     */
    public function pdf($id)
    {
        $expediente = $this->expedients()->findOrFail($id);
        $this->authorize('view', $expediente);
        $dades[] = $expediente;
        $vista = $expediente->TipoExpediente->vista;

        return self::hazPdf("pdf.expediente.$vista",$dades)->stream();
    }
    /*
    * show($id) return vista
    * busca en model de dades i el mostra amb vista show
    */

    public function show($id)
    {
        $elemento = $this->expedients()->findOrFail($id);
        $this->authorize('view', $elemento);
        $modelo = $this->model;
        return view('expediente.show', compact('elemento', 'modelo'));
    }

    /**
     * Elimina un expedient amb autorització explícita.
     *
     * @param int|string $id
     */
    public function destroy($id)
    {
        $this->authorize('delete', $this->expedients()->findOrFail($id));
        return parent::destroy($id);
    }


    
}
