const dispatchUrl = 'https://api.github.com/repos/RockyBhoi/kotak/actions/workflows/main.yml/dispatches';
const maxDelayMs = 45 * 60 * 1000;

export default {
    async scheduled(controller, env) {
        const age = Date.now() - controller.scheduledTime;
        if (!Number.isFinite(age) || age > maxDelayMs) {
            throw new Error('Scheduled dispatch is too old');
        }

        const mode = env.PAPER_DISPATCH_MODE ?? 'preflight';
        if (!['preflight', 'auto'].includes(mode) || !env.GITHUB_DISPATCH_TOKEN) {
            throw new Error('Configure the dispatch mode and GitHub secret binding');
        }

        const response = await fetch(dispatchUrl, {
            method: 'POST',
            redirect: 'manual',
            headers: {
                Accept: 'application/vnd.github+json',
                Authorization: `Bearer ${env.GITHUB_DISPATCH_TOKEN}`,
                'Content-Type': 'application/json',
                'User-Agent': 'kotak-paper-dispatcher',
            },
            body: JSON.stringify({
                ref: 'main',
                inputs: { mode, dispatch_source: 'cloudflare-workers' },
            }),
        });
        if (!response.ok) {
            throw new Error(`GitHub dispatch failed (HTTP ${response.status})`);
        }
        console.info(`GitHub accepted ${mode} dispatch (HTTP ${response.status})`);
    },
};
