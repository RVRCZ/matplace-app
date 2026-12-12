import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            // embed.ts: the calculator inside another site's iframe, without three.js (resources/views/layouts/embed.blade.php)
            input: ['resources/css/app.css', 'resources/js/app.ts', 'resources/js/embed.ts'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    build: {
        chunkSizeWarningLimit: 1200,
        // the deploy builds beside the live files (MP_BUILD_DIR=build-next) and swaps them in when the build is whole
        // (scripts/deploy_server.sh): a build straight into public/build leaves the site without its manifest for seconds.
        // Only the place changes: the addresses inside the files stay /build/, where they are moved to.
        outDir: process.env.MP_BUILD_DIR ? `public/${process.env.MP_BUILD_DIR}` : undefined,
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
