import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import i18n from 'laravel-vue-i18n/vite';
import { mainLines, pageGroupLines } from './resources/js/Support/localeMessages.js';

// SCRUM-480 (TT-9.3b): Laravel's own groups (auth, validation...) are worded by the server, so they're left out of the
// generated lang/php_{locale}.json the browser loads -- English users' bundle doesn't carry them.
// SCRUM-487: so are the page groups (`legal`): `php_{locale}.json?group=legal` is that group alone, its own chunk,
// loaded with the pages that show it (resources/js/Support/i18n.js).
const langGroups = {
    name: 'lang-groups',
    enforce: 'pre',
    transform(code, id) {
        const match = id.match(/[\\/]lang[\\/]php_[\w-]+\.json(?:\?(.*))?$/);
        if (!match) return null;

        const group = new URLSearchParams(match[1] ?? '').get('group');
        const lines = JSON.parse(code);

        return { code: JSON.stringify(group ? pageGroupLines(lines, group) : mainLines(lines)), map: null };
    },
};

export default defineConfig({
    plugins: [
        laravel({
            input: 'resources/js/app.js',
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        // SCRUM-480 (TT-9.3b): lang/{locale}/*.php -> lang/php_{locale}.json (gitignored), parsed in JavaScript -- the
        // build needs no PHP. Read by resources/js/Support/i18n.js.
        i18n(),
        langGroups,
    ],
    server: {
        host: '0.0.0.0',
        port: 5173,
        strictPort: true,
        hmr: {
            host: 'localhost',
        },
        // TT-3.1c/SCRUM-276: node_modules grew enough (amazon-chime-sdk-js alone adds hundreds
        // of files) that native inotify-based watching started hitting this host's
        // fs.inotify.max_user_instances limit inside the bind-mounted Docker container, crashing
        // the dev server on startup with EMFILE. Polling sidesteps the host's inotify limits
        // entirely -- the standard fix for this exact Docker+bind-mount failure mode.
        watch: {
            usePolling: true,
        },
    }
});
