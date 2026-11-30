import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import i18n from 'laravel-vue-i18n/vite';
import { withoutServerOnlyGroups } from './resources/js/Support/localeMessages.js';

// SCRUM-480 (TT-9.3b): Laravel's own groups (auth, validation...) are worded by the server, so they're left out of the
// generated lang/php_{locale}.json the browser loads -- English users' bundle doesn't carry them.
const serverOnlyLangGroups = {
    name: 'server-only-lang-groups',
    enforce: 'pre',
    transform(code, id) {
        if (!/[\\/]lang[\\/]php_[\w-]+\.json(\?.*)?$/.test(id)) return null;

        return { code: JSON.stringify(withoutServerOnlyGroups(JSON.parse(code))), map: null };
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
        serverOnlyLangGroups,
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
