<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up()
    {
        DB::table('menu')
            ->where('status', '<>', 'Nonaktif')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('resep')
                    ->whereColumn('resep.menu_id', 'menu.id');
            })
            ->update(['status' => 'Nonaktif']);
    }

    public function down()
    {
    }
};
