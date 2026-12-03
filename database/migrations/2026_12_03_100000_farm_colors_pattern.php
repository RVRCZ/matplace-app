<?php

use App\Domain\Farm\ColorPatterns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Filaments of more colours than one (docs/AL.md §27): `pattern` = solid | dual | triple | rainbow, `hexes` = the real
 * colours of a patterned spool (JSON list of #rrggbb; null for a plain one). The patterned spools of the catalogue are
 * marked by their codes (ColorPatterns::CATALOGUE); an empty database has none of them and nothing happens.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('farm_colors', 'pattern')) {
            Schema::table('farm_colors', function (Blueprint $table) {
                $table->string('pattern', 16)->default('solid');
            });
        }
        if (! Schema::hasColumn('farm_colors', 'hexes')) {
            Schema::table('farm_colors', function (Blueprint $table) {
                $table->json('hexes')->nullable();
            });
        }
        ColorPatterns::fill();
    }

    public function down(): void
    {
        foreach (['pattern', 'hexes'] as $column) {
            if (Schema::hasColumn('farm_colors', $column)) {
                Schema::table('farm_colors', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
