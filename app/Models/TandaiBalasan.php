<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Tanda "jawaban buruk" pada balasan Richard (lihat migrasi P1a). */
class TandaiBalasan extends Model
{
    protected $table = 'tandai_balasan';

    protected $guarded = [];
}
