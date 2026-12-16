'use strict';

(function () {
    function getHelpers() {
        return window.intranetUiHelpers || {};
    }

    function openModal(id) {
        var helpers = getHelpers();
        if (typeof helpers.showModal === 'function') {
            helpers.showModal(id);
            return;
        }

        var modalElement = document.getElementById(id);
        if (!modalElement) {
            return;
        }

        if (window.bootstrap && window.bootstrap.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(modalElement).show();
            return;
        }
    }

    function hideModal(id) {
        var helpers = getHelpers();
        if (typeof helpers.hideModal === 'function') {
            helpers.hideModal(id);
            return;
        }

        var modalElement = document.getElementById(id);
        if (!modalElement) {
            return;
        }

        if (window.bootstrap && window.bootstrap.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(modalElement).hide();
            return;
        }
    }

    function updateActaButton(activeTab) {
        var buttons = document.querySelectorAll('.fct-acta-btn');
        if (!buttons.length) {
            return;
        }

        buttons.forEach(function (button) {
            button.style.display = 'none';
        });

        if (activeTab === '#tab_LOE' || activeTab === '#tab_LOGSE') {
            document.querySelectorAll(activeTab + ' .fct-acta-btn').forEach(function (button) {
                button.style.display = '';
            });
        }
    }

    function getActiveTabHref() {
        var activeLink = document.querySelector('.nav-tabs li.active a[data-toggle="tab"], .nav-tabs li.active a[data-bs-toggle="tab"]');
        return activeLink ? activeLink.getAttribute('href') : null;
    }

    function activateTabByHref(href) {
        if (!href) {
            return false;
        }

        var selector = 'a[href="' + href + '"][data-toggle="tab"], a[href="' + href + '"][data-bs-toggle="tab"]';
        var link = document.querySelector(selector);
        if (!link) {
            return false;
        }

        if (window.bootstrap && window.bootstrap.Tab) {
            window.bootstrap.Tab.getOrCreateInstance(link).show();
            return true;
        }

        link.click();
        return true;

    }

    function initAvalTabs() {
        var path = window.location.pathname || '';
        if (path.indexOf('/avalFct') === -1) {
            return;
        }

        var storageKey = 'alumnofct_aval_tab';
        var storedTab = localStorage.getItem(storageKey);

        if (storedTab && activateTabByHref(storedTab)) {
            updateActaButton(storedTab);
        } else {
            updateActaButton(getActiveTabHref());
        }

        document.querySelectorAll('a[data-toggle="tab"], a[data-bs-toggle="tab"]').forEach(function (link) {
            link.addEventListener('shown.bs.tab', function (event) {
                var href = event.target ? event.target.getAttribute('href') : null;
                if (href) {
                    localStorage.setItem(storageKey, href);
                    updateActaButton(href);
                }
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        initAvalTabs();

        document.querySelectorAll('.download').forEach(function (button) {
            button.addEventListener('click', function (event) {
                event.preventDefault();
                button.setAttribute('href', '');
                openModal('password');
            });
        });

        document.querySelectorAll('#seleccion .submit').forEach(function (button) {
            button.addEventListener('click', function (event) {
                event.preventDefault();

                var checkAll = document.getElementById('checkall');
                if (checkAll) {
                    checkAll.checked = false;
                }

                var formSeleccion = document.getElementById('formSeleccion');
                if (formSeleccion) {
                    formSeleccion.submit();
                }
            });
        });

        var mostraDiv = document.getElementById('mostraDiv');
        var divSignatura = document.getElementById('divSignatura');
        if (mostraDiv && divSignatura) {
            mostraDiv.addEventListener('change', function () {
                divSignatura.style.display = mostraDiv.checked ? '' : 'none';
            });
        }

        var saoAction = document.getElementById('accion');
        var saoPasswordLabel = document.getElementById('sao-password-label');
        var decryptFields = document.getElementById('decrypt-fields');
        var itacaHelp = document.getElementById('itaca-import-help');
        function updateSaoAction(clearPassword) {
            var importing = saoAction && saoAction.value === 'importa';
            if (saoPasswordLabel && saoAction) {
                saoPasswordLabel.textContent = importing ? saoAction.dataset.itacaPasswordLabel : saoAction.dataset.saoPasswordLabel;
            }
            var password = document.getElementById('sao-password');
            if (password && clearPassword === true) password.value = '';
            if (decryptFields) {
                if (importing) decryptFields.hidden = true;
                decryptFields.querySelectorAll('input').forEach(function (input) {
                    input.disabled = importing;
                    if (importing) input.value = '';
                });
            }
            if (itacaHelp) itacaHelp.hidden = !importing;
        }
        if (saoAction) saoAction.addEventListener('change', function () { updateSaoAction(true); });
        updateSaoAction(false);
        var passwordForm = document.getElementById('formPassword');
        if (passwordForm) passwordForm.addEventListener('submit', function () {
            passwordForm.action = saoAction && saoAction.value === 'importa' ? saoAction.dataset.itacaUrl : '/externalAuth';
        });

        document.querySelectorAll('#password .submit').forEach(function (button) {
            button.addEventListener('click', function (event) {
                event.preventDefault();
                var importing = saoAction && saoAction.value === 'importa';
                var form = document.getElementById('formPassword');
                if (form && typeof form.reportValidity === 'function' && !form.reportValidity()) return;
                if (!importing) localStorage.setItem('cur_modal', '#password');
                hideModal('password');

                var formPassword = document.getElementById('formPassword');
                if (formPassword) {
                    updateSaoAction();
                    formPassword.action = importing ? saoAction.dataset.itacaUrl : '/externalAuth';
                    formPassword.submit();
                }

                button.setAttribute('href', '');
                if (!importing) openModal('loading');
            });
        });
    });
})();
