(function () {
    if (window.CSIDocumentation) return;

    let sequence = 0;
    let initialized = false;
    let mermaidLoading;

    function loadMermaid(url) {
        if (window.mermaid) return Promise.resolve();
        if (!mermaidLoading) {
            mermaidLoading = new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = url;
                script.onload = resolve;
                script.onerror = () => {
                    mermaidLoading = undefined;
                    script.remove();
                    reject(new Error('Mermaid could not be loaded'));
                };
                document.head.append(script);
            });
        }
        return mermaidLoading;
    }

    window.CSIDocumentation = {
        async render() {
            const blocks = document.querySelectorAll('.csi-docs pre > code.language-mermaid');
            if (!blocks.length) return;
            try {
                await loadMermaid(document.querySelector('.docs-markdown').dataset.mermaidSrc);
            } catch (error) {
                for (const block of blocks) {
                    const message = document.createElement('p');
                    message.className = 'docs-diagram-error';
                    message.textContent = '流程图组件加载失败，刷新页面可重试。以下保留原文。';
                    block.parentElement.before(message);
                }
                return;
            }
            if (!initialized) {
                window.mermaid.initialize({
                    startOnLoad: false,
                    securityLevel: 'strict',
                    theme: 'default',
                    suppressErrorRendering: true,
                    maxTextSize: 100000,
                });
                initialized = true;
            }

            for (const block of blocks) {
                const source = block.parentElement;
                if (source.dataset.diagramAttempted) continue;
                source.dataset.diagramAttempted = 'true';
                try {
                    const result = await window.mermaid.render('csi-doc-diagram-' + (++sequence), block.textContent);
                    if (!source.isConnected) continue;
                    const diagram = document.createElement('div');
                    diagram.className = 'docs-diagram';
                    diagram.innerHTML = result.svg;
                    source.replaceWith(diagram);
                } catch (error) {
                    if (!source.isConnected) continue;
                    const message = document.createElement('p');
                    message.className = 'docs-diagram-error';
                    message.textContent = '此流程图暂时无法渲染，以下保留原文。';
                    source.before(message);
                }
            }
        },
    };

    // The admin uses PJAX; handle both direct visits and navigation inside it.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => window.CSIDocumentation.render());
    } else {
        window.CSIDocumentation.render();
    }
    if (window.jQuery) {
        window.jQuery(document).on('pjax:end.csiDocumentation', () => window.CSIDocumentation.render());
    }
})();
