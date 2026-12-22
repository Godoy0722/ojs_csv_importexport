document.addEventListener("DOMContentLoaded", function() {
    var config = window.csvStandardizePluginConfig;
    if (!config) return;

    var labels = config.labels;
    var headerStyle = "padding:0.5rem 0.75rem; text-align:left; border-bottom:2px solid #BBBBBB; color:#222222; font-weight:700;";
    var cellStyle = "padding:0.75rem; vertical-align:top;";

    pkp.eventBus.$on("form-success", function(formId, response) {
        if (formId !== config.formId) return;

        var container = document.getElementById("csvStandardizeResults");

        if (response.error) {
            container.innerHTML = buildError(response.error);
        } else {
            download(response.csv, response.fileName);
            container.innerHTML = buildResult(response);
        }
        container.scrollIntoView({ behavior: "smooth", block: "start" });
    });

    function buildResult(response) {
        var intro = "<p style='margin:0;'>" + labels.downloaded.replace("{$fileName}", escapeHtml(response.fileName)) + "</p>";
        intro += "<p style='margin:0.5rem 0 0; color:#505050;'>" + escapeHtml(labels.importType) + ": <b>" + escapeHtml(response.importTypeLabel) + "</b></p>";
        if (!response.changed) {
            intro += "<p style='margin:0.5rem 0 0; color:#505050;'>" + labels.alreadyMatch + "</p>";
        }
        if (response.reordered) {
            intro += "<p style='margin:0.5rem 0 0; color:#505050;'>" + labels.reordered + "</p>";
        }

        var html = messageBox("#00B24E", intro);
        if (response.missingRequired.length) {
            html += warningBox(response.missingRequired);
        }
        if (response.removed.length || response.added.length) {
            html += buildColumnTable(response.removed, response.added, response.removedWithData);
        }
        return "<div style='margin-bottom:1.5rem;'>" + html + "</div>";
    }

    function buildColumnTable(removed, added, removedWithData) {
        var removedNames = removed.map(function(column) {
            return escapeHtml(column) + (removedWithData.indexOf(column) === -1 ? "" : " *");
        });

        var html = "<div style='border:1px solid #BBBBBB; border-radius:4px; overflow-x:auto;'>";
        html += "<table style='width:100%; border-collapse:separate; border-spacing:0; table-layout:fixed; font-size:0.875rem;'>";
        html += "<thead><tr style='background:#FFFFFF;'>";
        html += "<th style='" + headerStyle + "'>" + escapeHtml(labels.removed.replace("{$count}", removed.length)) + "</th>";
        html += "<th style='" + headerStyle + " border-left:1px solid #BBBBBB;'>" + escapeHtml(labels.added.replace("{$count}", added.length)) + "</th>";
        html += "</tr></thead><tbody><tr>";
        html += "<td style='" + cellStyle + "'>" + columnList(removedNames, "#D00A6C") + "</td>";
        html += "<td style='" + cellStyle + " border-left:1px solid #BBBBBB;'>" + columnList(added.map(escapeHtml), "#00B24E") + "</td>";
        html += "</tr></tbody></table></div>";

        if (removedWithData.length) {
            html += "<p style='margin:0.5rem 0 0; font-size:0.8125rem; color:#D97706;'>* " + labels.removedWithData + "</p>";
        }
        return html;
    }

    function columnList(names, color) {
        if (!names.length) {
            return "<span style='color:#505050; font-style:italic;'>" + escapeHtml(labels.none) + "</span>";
        }
        return "<span style='font-family:monospace; font-weight:700; color:" + color + "; line-height:1.5rem; overflow-wrap:anywhere;'>" + names.join(", ") + "</span>";
    }

    function warningBox(columns) {
        var content = "<p style='margin:0 0 0.5rem; font-weight:700; color:#5C3D00;'>" + escapeHtml(labels.missingRequiredTitle) + "</p>";
        content += "<p style='margin:0;'>" + escapeHtml(labels.missingRequired.replace("{$columns}", columns.join(", "))) + "</p>";
        content += "<p style='margin:0.5rem 0 0;'>" + escapeHtml(labels.missingRequiredHint) + "</p>";
        return "<div style='margin-bottom:1rem; padding:1rem 1.25rem; background:#FFF3E0; border-left:4px solid #D97706; border-radius:2px; font-size:0.875rem; line-height:1.5rem; color:#5C3D00;'>" + content + "</div>";
    }

    function messageBox(accent, content) {
        return "<div style='margin-bottom:1rem; padding:1rem 1.25rem; background:#F3F6F9; border-left:4px solid " + accent + "; border-radius:2px; font-size:0.875rem; line-height:1.5rem; color:#222222;'>" + content + "</div>";
    }

    function buildError(error) {
        var content = "<p style='margin:0 0 0.5rem; font-weight:700; color:#D00A6C;'>" + escapeHtml(error.title) + "</p>";
        content += "<p style='margin:0;'>" + escapeHtml(error.message) + "</p>";
        if (error.hint) {
            content += "<p style='margin:0.5rem 0 0; color:#505050;'>" + escapeHtml(error.hint) + "</p>";
        }
        return "<div style='margin-bottom:1.5rem;'>" + messageBox("#D00A6C", content) + "</div>";
    }

    function download(base64, fileName) {
        var bytes = Uint8Array.from(atob(base64), function(character) {
            return character.charCodeAt(0);
        });
        var url = URL.createObjectURL(new Blob([bytes], { type: "text/csv" }));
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

    function escapeHtml(str) {
        var div = document.createElement("div");
        div.appendChild(document.createTextNode(String(str)));
        return div.innerHTML;
    }
});
