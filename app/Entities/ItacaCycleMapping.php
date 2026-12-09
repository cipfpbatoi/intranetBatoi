<?php

declare(strict_types=1);

namespace Intranet\Entities;

use Illuminate\Database\Eloquent\Model;

/** Equivalència compartida i explícita entre una denominació ITACA i un cicle local. */
class ItacaCycleMapping extends Model
{
    /** Taula de correspondències exclusiva d'ITACA. */
    protected $table = 'itaca_cycle_mappings';

    /** Camps modificables després de la confirmació en consola. */
    protected $fillable = ['source_key', 'source_name', 'cycle_id'];
}
