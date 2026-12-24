<?php

namespace App\Domain\Files;

use App\Models\ModelFile;
use App\Models\User;

/**
 * A model we generated (from a photo or from words) costs us money to make, so its geometry is handed out only to a
 * signed-in visitor (plan of 23 Dec 2026, stage 3; Roman 24 Dec 2026: "dáme stažení po registraci"). Looking at the
 * model and ordering its print stay open to everybody. A model edited or painted from a generated one is gated too:
 * it remembers its source (tool_params.source, tool_params.paint.source).
 *
 * Uploads and the models of the parametric tools are not gated. Switch: features.download_needs_account.
 */
class DownloadGate
{
    /** How far back a chain of edits is followed. */
    private const HOPS = 8;

    /** The tools whose model is generated (config/tools.php). */
    public const TOOLS = ['figure', 'pet'];

    public static function on(): bool
    {
        return (bool) config('features.download_needs_account');
    }

    /** True when a page of this tool must not promise a guest a download without signing up. */
    public static function promised(?string $tool): bool
    {
        return self::on() && auth()->guest() && in_array($tool, self::TOOLS, true);
    }

    /** True when the file is a generated model or was made from one. */
    public static function generated(ModelFile $file): bool
    {
        for ($i = 0, $f = $file; $f && $i < self::HOPS; $i++) {
            if ($f->origin === 'generated') {
                return true;
            }
            $params = (array) $f->tool_params;
            $source = $params['source'] ?? ($params['paint']['source'] ?? null);
            $f = is_string($source) && $source !== '' ? ModelFile::where('uuid', $source)->first() : null;
        }

        return false;
    }

    /** True when this visitor has to sign in before the file is given. */
    public static function refused(ModelFile $file, ?User $user): bool
    {
        return $user === null && self::on() && self::generated($file);
    }
}
