(() => {
    const isolateTableScroll = (wrapper) => {
        if (!(wrapper instanceof HTMLElement) || wrapper.dataset.scrollIsolated === 'true') {
            return;
        }

        const scrollContainer = wrapper.parentElement;
        const wrapperHost = scrollContainer?.parentElement;
        if (!wrapperHost || !scrollContainer.classList.contains('table-responsive')) {
            return;
        }

        // With scrollX, DataTables adds separate tables for the header and footer.
        const table = wrapper.querySelector('.dataTables_scrollBody > table.dataTable')
            || wrapper.querySelector('table.dataTable');
        let scrollContent = table;
        while (scrollContent && scrollContent.parentElement !== wrapper) {
            scrollContent = scrollContent.parentElement;
        }
        if (!scrollContent) {
            return;
        }

        wrapperHost.insertBefore(wrapper, scrollContainer);
        wrapper.insertBefore(scrollContainer, scrollContent);
        scrollContainer.appendChild(scrollContent);
        wrapper.dataset.scrollIsolated = 'true';
    };

    const scan = (root) => {
        if (root instanceof HTMLElement && root.matches('.dataTables_wrapper')) {
            isolateTableScroll(root);
        }

        root.querySelectorAll?.('.dataTables_wrapper').forEach(isolateTableScroll);
    };

    scan(document);

    const observer = new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
            mutation.addedNodes.forEach((node) => {
                if (node instanceof HTMLElement) {
                    scan(node);
                }
            });
        });
    });

    observer.observe(document.body, { childList: true, subtree: true });
})();
