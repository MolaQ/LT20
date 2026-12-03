import tailwindcss from '@tailwindcss/vite';
import laravel from 'laravel-vite-plugin';
import { fontsource } from 'laravel-vite-plugin/fonts';
import { defineConfig, lazyPlugins } from 'vite-plus';

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
            ],
            refresh: true,
            // Inter do tekstu, Space Grotesk do nagłówków i liczb; pliki z paczek @fontsource (bez pobierania z sieci przy budowaniu).
            fonts: [
                fontsource('Inter', {
                    weights: [400, 500, 600, 700],
                    subsets: ['latin', 'latin-ext'],
                }),
                fontsource('Space Grotesk', {
                    weights: [500, 600, 700],
                    subsets: ['latin', 'latin-ext'],
                }),
                // Anton: wysoki krój plakatowy grafik zawodników (karty w panelu, resources/css/player-graphics.css).
                fontsource('Anton', {
                    weights: [400],
                    subsets: ['latin', 'latin-ext'],
                }),
            ],
        }),
        tailwindcss(),
    ]),
    server: {
        cors: true,
        watch: {
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                '**/storage/framework/views/**',
                '**/vendor/**',
            ],
        },
    },
});
