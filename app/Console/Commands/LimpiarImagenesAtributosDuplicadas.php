<?php

namespace App\Console\Commands;

use App\Models\AttributeValue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Antes, subir una imagen a un valor de atributo (imagen general del valor) la AGREGABA
 * a metadata.images en vez de reemplazarla. Como front y web muestran images[0], quedaba
 * visible la primera que se subió. Este comando deja solo la última imagen subida.
 * NO toca las imágenes por producto (attribute_value_product), que sí pueden ser varias.
 *
 * Por defecto es dry-run: lista lo que haría. Con --apply guarda y borra los archivos viejos.
 */
class LimpiarImagenesAtributosDuplicadas extends Command
{
    protected $signature = 'attributes:limpiar-imagenes-duplicadas
        {--value=* : IDs de attribute_values a procesar (por defecto todos)}
        {--apply : Aplicar los cambios (sin esto solo muestra)}';

    protected $description = 'Deja solo la última imagen subida en la imagen general de cada valor de atributo';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $disk = Storage::disk('public_uploads');
        $this->info($apply ? 'Modo APPLY' : 'Modo dry-run (usar --apply para aplicar)');

        // 1) Imágenes globales del valor
        $query = AttributeValue::query();
        if ($ids = $this->option('value')) {
            $query->whereIn('id', $ids);
        }
        $count = 0;
        foreach ($query->cursor() as $value) {
            $metadata = $value->metadata ?? [];
            $images = $metadata['images'] ?? [];
            if (!is_array($images) || count($images) <= 1) continue;

            $keep = end($images);
            $remove = array_values(array_filter($images, fn($p) => $p !== $keep));
            $count++;
            $this->line("Valor #{$value->id} \"{$value->value}\" (atributo {$value->attribute_id}): queda {$keep}, se borran " . implode(', ', $remove));

            if ($apply) {
                $metadata['images'] = [$keep];
                $value->update(['metadata' => $metadata]);
                foreach ($remove as $path) {
                    if ($this->unused($path) && $disk->exists($path)) $disk->delete($path);
                }
            }
        }

        $this->info($count ? "{$count} registro(s) con imágenes duplicadas." : 'No hay imágenes duplicadas.');
        return self::SUCCESS;
    }

    /** No borrar un archivo que siga referenciado en otro lado. */
    private function unused(string $path): bool
    {
        $needle = '%' . str_replace(['\\', '%', '_', '/'], ['\\\\', '\%', '\_', '\\\\/'], $path) . '%';
        $plain = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $path) . '%';
        $inValues = AttributeValue::where('metadata', 'like', $plain)->orWhere('metadata', 'like', $needle)->exists();
        $inPivot = DB::table('attribute_value_product')
            ->where('metadata_override', 'like', $plain)
            ->orWhere('metadata_override', 'like', $needle)
            ->exists();
        return !$inValues && !$inPivot;
    }
}
