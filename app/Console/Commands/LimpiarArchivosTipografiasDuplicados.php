<?php

namespace App\Console\Commands;

use App\Models\Typography;
use App\Models\TypographyFile;
use App\Services\FontCacheService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Deja un solo archivo por tipografía: el último subido.
 *
 * Hasta que TypographyController reemplazó los archivos al editar, re-subir
 * una fuente desde el admin agregaba otra fila en typography_files. La web
 * usaba el archivo más viejo y el PDF el más nuevo (ej. "Oswald sellos",
 * id 19: el archivo 24 está roto, el 25 es el bueno).
 *
 * Por defecto solo muestra lo que haría. Con --apply borra los archivos
 * viejos (fila + archivo en disco) y regenera el caché de fuentes de dompdf.
 * Con --file=ID se borran exactamente esos archivos en vez de "todos menos
 * el más nuevo".
 */
class LimpiarArchivosTipografiasDuplicados extends Command
{
    protected $signature = 'typographies:limpiar-archivos-duplicados
        {--typography=* : Solo estas tipografías (id)}
        {--file=* : Borrar exactamente estos typography_files (id) en vez de todos menos el más nuevo}
        {--apply : Escribir los cambios (sin esto solo muestra qué haría)}';

    protected $description = 'Borra los archivos duplicados de las tipografías y deja solo el último subido';

    public function handle(FontCacheService $fontCacheService): int
    {
        $aBorrar = $this->option('file')
            ? TypographyFile::whereIn('id', $this->option('file'))->get()
            : $this->todosMenosElMasNuevo();

        if ($aBorrar->isEmpty()) {
            $this->info('No hay archivos de tipografías para borrar.');
            return self::SUCCESS;
        }

        $nombres = Typography::withTrashed()->whereIn('id', $aBorrar->pluck('typography_id'))->pluck('name', 'id');
        $this->table(
            ['typography_id', 'tipografía', 'file_id', 'file_name', 'file_path', 'queda'],
            $aBorrar->map(fn($f) => [
                $f->typography_id,
                $nombres[$f->typography_id] ?? '?',
                $f->id,
                $f->file_name,
                $f->file_path,
                TypographyFile::where('typography_id', $f->typography_id)
                    ->whereNotIn('id', $aBorrar->pluck('id'))
                    ->pluck('id')->implode(', ') ?: '(ninguno)',
            ])
        );

        if (!$this->option('apply')) {
            $this->warn('Modo simulación: no se borró nada. Ejecutá con --apply para aplicar.');
            return self::SUCCESS;
        }

        foreach ($aBorrar as $file) {
            if (Storage::disk('public_uploads')->exists($file->file_path)) {
                Storage::disk('public_uploads')->delete($file->file_path);
            }
            $file->delete();
        }
        $this->info("Borrados {$aBorrar->count()} archivo(s).");

        $resultado = $fontCacheService->rebuild();
        $this->info('Caché de fuentes regenerado: ' . count($resultado['registered']) . ' registradas, ' . count($resultado['failed']) . ' con error.');
        foreach ($resultado['failed'] as $error) {
            $this->warn("  {$error}");
        }

        return self::SUCCESS;
    }

    private function todosMenosElMasNuevo()
    {
        $query = TypographyFile::query()->orderBy('id');
        if ($ids = $this->option('typography')) {
            $query->whereIn('typography_id', $ids);
        }

        return $query->get()
            ->groupBy('typography_id')
            ->filter(fn($files) => $files->count() > 1)
            ->flatMap(fn($files) => $files->slice(0, -1))
            ->values();
    }
}
