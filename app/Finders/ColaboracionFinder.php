<?php
namespace Intranet\Finders;

use Intranet\Entities\Colaboracion;

/**
 * Selecciona les col·laboracions del tutor per al document sol·licitat.
 */
class ColaboracionFinder extends Finder
{
    /**
     * Admet un estat o diversos estats sense alterar els filtres de tutor i cicle.
     */
    public function exec()
    {
        $colaboraciones = Colaboracion::MiColaboracion(null, $this->dni)
            ->where('tutor', $this->dni)
            ->whereIn('estado', (array) $this->document->estado)
            ->get();
        return $this->filter($colaboraciones);
    }

    /**
     * Marca les candidates segons els enviaments previs i les FCT associades.
     */
    public function filter(&$elements){
        foreach ($elements as $element){
            $element->marked = (!$this->existsActivity($element->id) && $this->checkFcts($this->document->fcts,count($element->Fcts)))?true:false;
        }
        return $elements;
    }

    /**
     * Comprova si la presència de FCT coincideix amb el document.
     */
    private function checkFcts($needsFcts,$existsFcts){
        if ($needsFcts && $existsFcts) {
            return true;
        }
        if (!$needsFcts && !$existsFcts) {
            return true;
        }
        return false;
    }


}
