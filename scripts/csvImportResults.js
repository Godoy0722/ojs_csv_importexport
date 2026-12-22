/**
 * CSV import results modal for OJS 3.3.
 *
 * Uses vue-js-modal as a content modal (not openDialog). Dialogs are
 * vertically centered with translateY(-75%) and a 30rem max-width, which
 * pushes a tall results report off-screen. Dialog.message also runs
 * DOMPurify, which strips the inline styles this report needs.
 */
(function() {
    var pluginConfig = null;
    var currentUuid = null;
    var MODAL_NAME = "csvImportResults";

    function init() {
        pluginConfig = window.csvImportPluginConfig;
        if (!pluginConfig || !window.pkp || !pkp.eventBus) {
            return;
        }

        if (pkp.localeKeys) {
            pkp.localeKeys["common.saving"] = pluginConfig.labels.importing || "Processing";
            pkp.localeKeys["form.saved"] = pluginConfig.labels.imported || "Saved";
        }

        pkp.eventBus.$on("form-success", function(fId, response) {
            if (fId !== pluginConfig.formId) {
                return;
            }

            response = normalizeImportResponse(response);

            if (!response.uuid && response.resultImportType === undefined) {
                if (pkp.eventBus.$emit) {
                    pkp.eventBus.$emit(
                        "notify",
                        response.errorMessage || "Import failed."
                    );
                }
                return;
            }

            if (response.resultDoiUrlFile) {
                downloadTextFile(response.resultDoiUrlFile.content, response.resultDoiUrlFile.name);
            }

            var page = getPageInstance();
            if (!page || !page.$modal || typeof page.$modal.show !== "function") {
                return;
            }

            currentUuid = response.uuid || null;

            var labels = pluginConfig.labels;
            var title = response.resultDryMode ? labels.dryModeTitle : labels.importCompleteTitle;
            var closeLabel = (pkp.localeKeys && pkp.localeKeys["common.close"]) || "Close";

            page.$modal.show(
                ResultsModal,
                {
                    title: title,
                    closeLabel: closeLabel,
                    bodyHtml: buildModalContent(response, labels, pluginConfig.downloadBaseUrl),
                    modalName: MODAL_NAME
                },
                {
                    name: MODAL_NAME,
                    height: "auto",
                    scrollable: true,
                    classes: "v--modal csv-import-results-modal",
                    width: "75%",
                    clickToClose: true
                },
                {
                    closed: function() {
                        callCleanup(currentUuid);
                        currentUuid = null;
                    }
                }
            );
        });
    }

    var ResultsModal = {
        props: ["title", "closeLabel", "bodyHtml", "modalName"],
        template:
            '<div class="modal">' +
                '<div class="modal__header">' +
                    '<h2 class="modal__title">{{ title }}</h2>' +
                    '<button class="modal__closeButton" type="button" @click="close">' +
                        '<span aria-hidden="true">&times;</span>' +
                        '<span class="-screenReader">{{ closeLabel }}</span>' +
                    "</button>" +
                "</div>" +
                '<div class="modal__content">' +
                    '<div v-html="bodyHtml"></div>' +
                    '<div class="modal__footer">' +
                        '<button class="pkpButton" type="button" @click="close">{{ closeLabel }}</button>' +
                    "</div>" +
                "</div>" +
            "</div>",
        methods: {
            close: function() {
                this.$modal.hide(this.modalName);
            }
        }
    };

    function normalizeImportResponse(response) {
        if (typeof response === "string") {
            try {
                response = JSON.parse(response);
            } catch (e) {
                return {};
            }
        }
        if (!response || typeof response !== "object") {
            return {};
        }
        if (
            response.status === true &&
            response.content &&
            typeof response.content === "object" &&
            !Array.isArray(response.content)
        ) {
            response = Object.assign({}, response, response.content);
        }
        return response;
    }

    function getPageInstance() {
        return pkp.registry && pkp.registry._instances
            ? pkp.registry._instances.app
            : null;
    }

    function buildModalContent(response, labels, downloadBaseUrl) {
        var html = "";

        html += buildIntro(response, labels);
        html += buildCurrentIssues(response);
        html += buildDoiUrlNotice(response);

        html += "<div style='display:flex; gap:1.5rem; flex-wrap:wrap; margin-bottom:1.5rem; padding:1rem; background:rgba(234,237,238,0.3); border:1px solid #BBBBBB; border-radius:4px;'>";
        var filesProcessed = response.resultFilesProcessed != null ? response.resultFilesProcessed : 0;
        var totalRows = response.resultTotalRows != null ? response.resultTotalRows : 0;
        var successfulRows = response.resultSuccessfulRows != null ? response.resultSuccessfulRows : 0;
        var createdRows = response.resultCreatedRows != null ? response.resultCreatedRows : 0;
        var updatedRows = response.resultUpdatedRows != null ? response.resultUpdatedRows : 0;
        var failedRows = response.resultFailedRows != null ? response.resultFailedRows : 0;

        html += summaryBadge(labels.filesProcessed, filesProcessed, "#222222");
        html += summaryBadge(labels.totalRows, totalRows, "#222222");
        html += summaryBadge(labels.successfulRows, successfulRows, "#00B24E");
        html += summaryBadge(labels.createdRows, createdRows, "#006798");
        html += summaryBadge(labels.updatedRows, updatedRows, "#0082BF");
        html += summaryBadge(labels.failedRows, failedRows, failedRows > 0 ? "#D00A6C" : "#222222");
        html += "</div>";

        if (response.resultPerFile && response.resultPerFile.length > 0) {
            for (var i = 0; i < response.resultPerFile.length; i++) {
                html += buildFileSection(response.resultPerFile[i], response.uuid, downloadBaseUrl, labels);
            }
        }

        return html;
    }

    function buildDoiUrlNotice(response) {
        if (!response.resultDoiUrlMessage) {
            return "";
        }

        return "<div style='margin-bottom:1.5rem; padding:1rem 1.25rem; background:#E6F2F8; border-left:4px solid #0082BF; border-radius:2px; font-size:0.875rem; line-height:1.5rem; color:#002C40;'>"
            + "<p style='margin:0;'>" + escapeHtml(response.resultDoiUrlMessage) + "</p></div>";
    }

    // Dry-run only. Names the issue that would be current after a real import,
    // whether that issue already exists in the journal or arrives in the CSV.
    function buildCurrentIssues(response) {
        var issues = response.resultCurrentIssues;
        if (!response.resultDryMode || !issues || !issues.length) {
            return "";
        }

        var html = "<div style='margin-bottom:1.5rem; padding:1rem 1.25rem; background:#E6F2F8; border-left:4px solid #0082BF; border-radius:2px; font-size:0.875rem; line-height:1.5rem; color:#002C40;'>";
        for (var i = 0; i < issues.length; i++) {
            if (!issues[i] || !issues[i].message) {
                continue;
            }
            html += "<p style='margin:" + (i === 0 ? "0" : "0.5rem 0 0") + ";'>" + escapeHtml(issues[i].message) + "</p>";
        }
        html += "</div>";
        return html;
    }

    function buildIntro(response, labels) {
        var isUsers = response.resultImportType === "users";
        var isDryMode = !!response.resultDryMode;

        var intro;
        if (isUsers) {
            intro = isDryMode ? labels.introUsersDryMode : labels.introUsers;
        } else {
            intro = isDryMode ? labels.introIssuesDryMode : labels.introIssues;
        }

        var failedRowsIntro = response.resultFailedRows != null ? response.resultFailedRows : 0;
        var accent = isDryMode ? "#0082BF" : (failedRowsIntro > 0 ? "#D00A6C" : "#00B24E");
        var hasInvalidFiles = response.resultInvalidFiles && response.resultInvalidFiles.length > 0;

        var html = "";
        html += "<div style='margin-bottom:1.5rem; padding:1rem 1.25rem; background:#F3F6F9; border-left:4px solid " + accent + "; border-radius:2px; font-size:0.875rem; line-height:1.5rem; color:#222222;'>";
        html += "<p style='margin:0 0 0.75rem;'>" + intro + "</p>";
        html += "<p style='margin:0; color:#505050;'>" + labels.legend + "</p>";
        if (hasInvalidFiles) {
            html += "<p style='margin:0.75rem 0 0; color:#505050;'>" + labels.invalidFilesHint + "</p>";
        }
        if (response.resultWarning) {
            html += "<p style='margin:0.75rem 0 0; padding:0.5rem 0.75rem; background:#FFF3E0; border-left:3px solid #D97706; border-radius:2px; color:#5C3D00; font-size:0.8125rem; line-height:1.4rem;'>" + escapeHtml(response.resultWarning) + "</p>";
        }
        if (isUsers && (response.resultUpdatedRows || 0) > 0 && labels.updatedUsersExplanation) {
            html += "<p style='margin:0.75rem 0 0; padding:0.5rem 0.75rem; background:#E6F2F8; border-left:3px solid #0082BF; border-radius:2px; color:#002C40; font-size:0.8125rem; line-height:1.4rem;'>" + labels.updatedUsersExplanation + "</p>";
        }
        html += "</div>";

        return html;
    }

    function summaryBadge(label, value, color) {
        return "<div style='text-align:center; flex:1; min-width:80px;'>" +
            "<div style='font-size:1.5rem; font-weight:700; color:" + color + "; line-height:2rem;'>" + value + "</div>" +
            "<div style='font-size:0.75rem; font-weight:400; color:#505050; line-height:1rem;'>" + label + "</div>" +
            "</div>";
    }

    function buildFileSection(file, uuid, downloadBaseUrl, labels) {
        var html = "";

        html += "<div style='margin-top:1rem; padding:0.5rem 0.75rem; background:#002C40; color:#FFFFFF; border-radius:4px 4px 0 0; font-family:monospace; font-size:0.875rem; font-weight:700;'>";
        html += "=== " + escapeHtml(file.filename) + " ===";
        html += "</div>";

        if (file.updatedUsers && file.updatedUsers.length > 0) {
            html += "<div style='margin-top:0.5rem; border:1px solid #BBBBBB; overflow-x:auto;'>";
            html += "<table style='width:100%; border-collapse:separate; border-spacing:0; font-family:monospace; font-size:0.75rem;'>";
            html += "<thead><tr style='background:#FFFFFF;'>";
            html += "<th style='padding:0.5rem 0.75rem; text-align:left; border-bottom:2px solid #BBBBBB; color:#01354F; font-weight:700;'>" + (labels.updatedUsersSection || "UPDATED USERS") + "</th>";
            html += "<th style='padding:0.5rem 0.75rem; text-align:left; width:80px; border-bottom:2px solid #BBBBBB; color:#01354F; font-weight:700;'>STATUS</th>";
            html += "</tr></thead><tbody>";

            for (var k = 0; k < file.updatedUsers.length; k++) {
                var email = file.updatedUsers[k];
                var updatedRowBg = k % 2 === 1 ? "background:rgba(234,237,238,0.3);" : "";
                html += "<tr style='" + updatedRowBg + "'>";
                html += "<td style='padding:0.375rem 0.75rem; border-bottom:1px solid #BBBBBB; color:#222222;'>" + escapeHtml(email) + "</td>";
                html += "<td style='padding:0.375rem 0.75rem; border-bottom:1px solid #BBBBBB; color:#006798; font-weight:700;'>UPDATED</td>";
                html += "</tr>";
            }

            html += "</tbody></table>";
            html += "</div>";
        }

        if (file.errors && file.errors.length > 0) {
            html += "<div style='margin-top:0.5rem; border:1px solid #BBBBBB; overflow-x:auto;'>";
            html += "<table style='width:100%; border-collapse:separate; border-spacing:0; font-family:monospace; font-size:0.75rem;'>";
            html += "<thead><tr style='background:#FFFFFF;'>";
            html += "<th style='padding:0.5rem 0.75rem; text-align:left; width:60px; border-bottom:2px solid #BBBBBB; color:#01354F; font-weight:700;'>ROW</th>";
            html += "<th style='padding:0.5rem 0.75rem; text-align:left; width:80px; border-bottom:2px solid #BBBBBB; color:#01354F; font-weight:700;'>STATUS</th>";
            html += "<th style='padding:0.5rem 0.75rem; text-align:left; border-bottom:2px solid #BBBBBB; color:#01354F; font-weight:700;'>ERROR</th>";
            html += "</tr></thead><tbody>";

            for (var j = 0; j < file.errors.length; j++) {
                var err = file.errors[j];
                var rowBg = j % 2 === 1 ? "background:rgba(234,237,238,0.3);" : "";
                html += "<tr style='" + rowBg + "'>";
                html += "<td style='padding:0.375rem 0.75rem; border-bottom:1px solid #BBBBBB; color:#505050;'>" + err.row + "</td>";
                html += "<td style='padding:0.375rem 0.75rem; border-bottom:1px solid #BBBBBB; color:#D00A6C; font-weight:700;'>FAILED</td>";
                html += "<td style='padding:0.375rem 0.75rem; border-bottom:1px solid #BBBBBB; color:#222222;'>" + escapeHtml(err.reason) + "</td>";
                html += "</tr>";
            }

            html += "</tbody></table>";
            html += "</div>";
        }

        var passed = file.successful;
        var created = file.created || (file.successful - (file.updated || 0));
        var updated = file.updated || 0;
        var failed = file.failed;
        var total = file.rows;
        html += "<div style='padding:0.5rem 0.75rem; font-family:monospace; font-size:0.75rem; border:1px solid #BBBBBB; border-radius:0 0 4px 4px; background:#FFFFFF;'>";
        html += "Result: <span style='color:#00B24E; font-weight:700;'>" + passed + " passed</span>, ";
        html += "<span style='color:#006798; font-weight:700;'>" + created + " created</span>, ";
        html += "<span style='color:#0082BF; font-weight:700;'>" + updated + " updated</span>, ";
        html += "<span style='color:" + (failed > 0 ? "#D00A6C" : "#222222") + "; font-weight:700;'>" + failed + " failed</span>";
        html += " (" + total + " total)";
        html += "</div>";

        if (file.invalidFile) {
            var sep = downloadBaseUrl.indexOf("?") === -1 ? "?" : "&";
            var url = downloadBaseUrl + sep + "uuid=" + encodeURIComponent(uuid) + "&filename=" + encodeURIComponent(file.invalidFile);
            html += "<div style='margin-top:0.25rem; padding:0.25rem 0.75rem;'>";
            html += "<a href='" + url + "' target='_blank' rel='noopener noreferrer' style='color:#006798; font-size:0.875rem; text-decoration:none;'>" + labels.invalidFiles + ": " + escapeHtml(file.invalidFile) + "</a>";
            html += "</div>";
        }

        return html;
    }

    function escapeHtml(str) {
        var div = document.createElement("div");
        div.appendChild(document.createTextNode(str == null ? "" : String(str)));
        return div.innerHTML;
    }

    function downloadTextFile(content, fileName) {
        var url = URL.createObjectURL(new Blob([content], { type: "text/plain" }));
        var link = document.createElement("a");
        link.href = url;
        link.download = fileName;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(function() {
            URL.revokeObjectURL(url);
        }, 1000);
    }

    function callCleanup(uuid) {
        if (!uuid || !pluginConfig || !pluginConfig.cleanupUrl) {
            return;
        }

        $.ajax({
            method: "POST",
            url: pluginConfig.cleanupUrl,
            headers: { "X-Csrf-Token": pkp.currentUser.csrfToken },
            data: { uuid: uuid }
        });
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", init);
    } else {
        init();
    }
})();
