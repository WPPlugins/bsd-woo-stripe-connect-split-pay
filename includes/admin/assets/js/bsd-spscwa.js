var $ = jQuery;
var bulk_editor_which_btn_clicked = "search";
var sppBulkRenderedQuery = null;

function sppBulkCloneQuery(query) {
    if (!query || typeof query !== "object") {
        return null;
    }
    var page = parseInt(query.paged, 10);
    return {
        search_type: query.search_type === "show-all" ? "show-all" : "search",
        filter_type: Array.isArray(query.filter_type) ? query.filter_type.slice() : [],
        filter_contain: Array.isArray(query.filter_contain) ? query.filter_contain.slice() : [],
        filter_value: Array.isArray(query.filter_value) ? query.filter_value.slice() : [],
        all_variations: query.all_variations === true,
        paged: Number.isFinite(page) && page > 0 ? page : 1
    };
}

/**
 * 3.8.10: move the product editor's Split Pay generation tokens forward after
 * WooCommerce's own AJAX variation save. Pressing Update with unsaved variation
 * edits makes WooCommerce save the variations by AJAX and then submit the form
 * from that request's done callback. The save advances the store's settings
 * generation, so without this the form posted the tokens it was rendered with
 * and the Update showed "Split Pay recipient settings changed after this page
 * loaded" for a change this page had just made. The server names the token it
 * moved from and to (spp_product_settings_variation_ajax_handoff); only inputs
 * still holding that exact "from" token move, so a change made by anyone else
 * is still refused. The done handler is added in a prefilter so it runs before
 * WooCommerce's own success and done callbacks submit the form.
 */
function sppAdvanceProductSettingsGeneration(from, to) {
    var moved = 0;
    if (!from || !to || from === to || from.indexOf("stable:") !== 0 || to.indexOf("stable:") !== 0) {
        return moved;
    }
    var inputs = document.querySelectorAll(
        'input[name="bsd_spp_product_settings_generation"], input[name^="bsd_spp_variation_settings_generation["]'
    );
    Array.prototype.forEach.call(inputs, function (input) {
        if (input.value === from) {
            input.value = to;
            moved++;
        }
    });
    return moved;
}

if ($ && typeof $.ajaxPrefilter === "function") {
    $.ajaxPrefilter(function (options, originalOptions, jqXHR) {
        var data = originalOptions ? originalOptions.data : null;
        var action = "";
        if (data && typeof data === "object") {
            action = data.action;
        } else if (typeof data === "string") {
            var match = /(?:^|&)action=([^&]*)/.exec(data);
            action = match ? decodeURIComponent(match[1]) : "";
        }
        if (action !== "woocommerce_save_variations") {
            return;
        }
        jqXHR.done(function () {
            sppAdvanceProductSettingsGeneration(
                jqXHR.getResponseHeader("X-SPP-Settings-Generation-From"),
                jqXHR.getResponseHeader("X-SPP-Settings-Generation")
            );
        });
    });
}

$(document).ready(function () {
    var is_bulk_edited = false;
    $(document).on("click", ".connect_stripe_account_modal_open", function () {
        $("#connect_stripe_account_modal_id").show();
        $("#bulk_connect_stripe_account").focus();
    });
    $(document).on("click", ".close_connect_stripe_account_modal_btn, .cancel_change_btn", function () {
        $("#connect_stripe_account_modal_id").hide();
    });

    $(document).on("click", ".apply_change_btn", function () {
        $(".sps-modal-footer .popup-loader").show();
        $(".apply_change_btn").hide();
        setTimeout(function () {

            var bulk_selected_account = $("#bulk_connect_stripe_account").val();
            $(".sspscwsca_select").val(bulk_selected_account);
            $('.select_account_btns .edit-form-ok-btn', document).trigger("click");
            $("#connect_stripe_account_modal_id").hide();
            $(".sps-modal-footer .popup-loader").hide();
            $(".apply_change_btn").show();
            is_bulk_edited = true;
        }, 1000);

    });

    window.onclick = function (event) {
        if (event.target == $("#connect_stripe_account_modal_id")[0]) {
            $("#connect_stripe_account_modal_id").hide();
        }
    }

    /** SC-7472: append one recipient row without touching ordinary bulk replace. */
    var sppAppendTargets = [];
    var sppAppendPreview = null;
    var sppBulkSaveInFlight = false;
    var sppAppendInFlight = false;
    var sppAppendRefreshInFlight = false;
    var sppAppendQuerySnapshot = null;
    var sppAppendTriggerIndex = 0;

    function sppAppendInvalidatePreview() {
        sppAppendPreview = null;
        $("#spp_bulk_append_preview").empty();
        $("#spp_bulk_append_conflict").val("");
        $("#spp_bulk_append_conflict_wrap").hide();
        $(".spp-bulk-append-apply-btn").prop("disabled", true);
    }

    function sppAppendCollectRenderedTargets() {
        var byId = {};
        $("input[name^='product_type[']").each(function () {
            var match = String($(this).attr("name") || "").match(/product_type\[(\d+)\]/);
            var type = String($(this).val() || "");
            if (match && (type === "simple" || type === "variable")) {
                byId[match[1]] = { id: parseInt(match[1], 10), type: type };
            }
        });
        return Object.keys(byId).map(function (id) { return byId[id]; });
    }

    function sppAppendSelectedTargets() {
        var selected = [];
        $("#spp_bulk_append_targets input[type=checkbox]:checked").each(function () {
            selected.push({
                id: parseInt($(this).attr("data-product-id"), 10),
                type: String($(this).attr("data-product-type") || "")
            });
        });
        return selected;
    }

    function sppAppendRenderTargets(targets) {
        var $fieldset = $("#spp_bulk_append_targets");
        $fieldset.find("label, br, .spp-no-targets").remove();
        targets.forEach(function (target) {
            var label = target.type === "simple" ? "Simple product" : "Variation";
            var $input = $("<input>", {
                type: "checkbox",
                checked: true,
                "data-product-id": target.id,
                "data-product-type": target.type
            });
            var $text = $("<span>", {
                "data-product-label-id": target.id,
                text: " " + label + " #" + target.id
            });
            $fieldset.append($("<label>").append($input, $text), "<br>");
        });
        if (!targets.length) {
            $fieldset.append($("<span>", { "class": "spp-no-targets", text: "No WooCommerce products or variations are shown on this page." }));
        }
    }

    function sppAppendRequestData(operation) {
        return {
            action: "spp_bulk_append_recipient",
            security: bsd_admin_plugin_vars.security,
            operation: operation,
            targets: JSON.stringify(sppAppendSelectedTargets()),
            account_id: $("#spp_bulk_append_account").val(),
            transfer_type: $("#spp_bulk_append_transfer_type").val(),
            transfer_value: $.trim($("#spp_bulk_append_transfer_value").val()),
            shipping_type: $("#spp_bulk_append_shipping_type").val(),
            shipping_value: $.trim($("#spp_bulk_append_shipping_value").val()),
            conflict_resolution: $("#spp_bulk_append_conflict").val(),
			fingerprints: JSON.stringify(sppAppendPreview ? sppAppendPreview.fingerprints : {}),
			preview_generation: sppAppendPreview ? sppAppendPreview.generation : "",
			preview_identity_generation: sppAppendPreview ? sppAppendPreview.identity_generation : "",
			preview_token: sppAppendPreview ? sppAppendPreview.preview_token : ""
        };
    }

    function sppAppendErrorMessage(xhr) {
        if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
            return xhr.responseJSON.data.message;
        }
        return "Split Pay could not complete that request. Nothing was changed.";
    }

    function sppAppendSetBusy(busy) {
        sppAppendInFlight = busy;
        $(".spp-bulk-append-loader").toggle(busy);
        $(".spp-bulk-append-preview-btn, .spp-bulk-append-close").prop("disabled", busy);
        $("#spp_bulk_append_account, #spp_bulk_append_transfer_type, #spp_bulk_append_transfer_value, #spp_bulk_append_shipping_type, #spp_bulk_append_shipping_value, #spp_bulk_append_conflict, #spp_bulk_append_targets input").prop("disabled", busy);
        if (busy) {
            $(".spp-bulk-append-apply-btn").prop("disabled", true);
        }
    }

    function sppAppendCloseModal() {
        $("#spp_bulk_append_modal").hide().trigger("spp:modal-closed");
    }

    function sppAppendFocusRefreshedResults() {
        var $buttons = $(".product-result .spp-bulk-append-open");
        var $target = $buttons.eq(sppAppendTriggerIndex);
        if (!$target.length) {
            $target = $buttons.first();
        }
        if ($target.length) {
            $target.trigger("focus");
            return;
        }
        var $results = $(".product-result").first();
        if ($results.length) {
            $results.attr("tabindex", "-1").trigger("focus");
        }
    }

    function sppAppendCanApply() {
        if (!sppAppendPreview || sppAppendPreview.counts.blocked > 0) {
            return false;
        }
        if (sppAppendPreview.counts.conflict > 0) {
            var resolution = $("#spp_bulk_append_conflict").val();
            if (!resolution) {
                return false;
            }
            if (resolution === "merge") {
                return !sppAppendPreview.items.some(function (item) {
                    return item.status === "conflict" && !item.mergeable;
                });
            }
        }
        return sppAppendPreview.counts.selected > 0;
    }

    function sppAppendRenderPreview(data) {
        data.items.forEach(function (item) {
            var prefix = item.product_type === "variation" ? "Variation" : "Simple product";
            $("[data-product-label-id='" + item.id + "']").text(" " + prefix + " — " + item.title + " (#" + item.id + ")");
        });

        var summary = data.counts.selected + " selected (" + data.counts.simple + " simple, " + data.counts.variation + " variations): "
            + data.counts.append + " append, " + data.counts.already_present + " already present, "
            + data.counts.conflict + " conflict, " + data.counts.blocked + " blocked. Rows: "
            + data.before_rows + " → " + data.after_rows + ".";
        var $preview = $("#spp_bulk_append_preview").empty();
        $preview.append($("<p>").append($("<strong>").text(summary)));
        var $list = $("<ul>");
        data.items.forEach(function (item) {
            $list.append($("<li>").text(item.title + ": " + item.message + " (" + item.before_rows + " → " + item.after_rows + ")"));
        });
        $preview.append($list);

        if (data.counts.conflict > 0) {
            $("#spp_bulk_append_conflict_wrap").show();
        } else {
            $("#spp_bulk_append_conflict_wrap").hide();
        }
        $(".spp-bulk-append-apply-btn").prop("disabled", !sppAppendCanApply());
    }

    $(document).on("input change", "#bulk-editor-save .our-pro-table select, #bulk-editor-save .our-pro-table input", function () {
        $("#bulk-editor-save").data("spp-unsaved", true);
    });

    $(document).on("click", ".spp-bulk-append-open", function () {
        if (sppBulkSaveInFlight || sppAppendInFlight || sppAppendRefreshInFlight || is_bulk_edited || $("#bulk-editor-save").data("spp-unsaved") || $("#bulk-editor-save .edited_fields").length) {
            window.alert("Save your current Bulk Editor changes before appending a recipient.");
            return;
        }
        var renderedQuery = sppBulkCloneQuery(sppBulkRenderedQuery);
        if (!renderedQuery) {
            window.alert("Run a Bulk Editor search before appending a recipient.");
            return;
        }
        sppAppendTargets = sppAppendCollectRenderedTargets();
        if (!sppAppendTargets.length) {
            window.alert("No WooCommerce products or variations are shown on this page.");
            return;
        }
        sppAppendQuerySnapshot = renderedQuery;
        sppAppendTriggerIndex = $(".spp-bulk-append-open").index(this);
        if (sppAppendTriggerIndex < 0) {
            sppAppendTriggerIndex = 0;
        }
        sppAppendRenderTargets(sppAppendTargets);
        sppAppendInvalidatePreview();
        $("#spp_bulk_append_modal").show();
        $("#spp_bulk_append_account").focus();
    });

    $(document).on("click", ".spp-bulk-append-close", function () {
        if (!sppAppendInFlight) {
            sppAppendCloseModal();
        }
    });
    $(document).on("click", "#spp_bulk_append_modal", function (event) {
        if (event.target === this && !sppAppendInFlight) {
            sppAppendCloseModal();
        }
    });

    $(document).on("change", "#spp_bulk_append_shipping_type", function () {
        $("#spp_bulk_append_shipping_value_wrap").toggle($(this).val() !== "none");
        if ($(this).val() === "none") {
            $("#spp_bulk_append_shipping_value").val("");
        }
        sppAppendInvalidatePreview();
    });
    $(document).on("input change", "#spp_bulk_append_account, #spp_bulk_append_transfer_type, #spp_bulk_append_transfer_value, #spp_bulk_append_shipping_value, #spp_bulk_append_targets input", function () {
        sppAppendInvalidatePreview();
    });
    $(document).on("change", "#spp_bulk_append_conflict", function () {
        $(".spp-bulk-append-apply-btn").prop("disabled", !sppAppendCanApply());
    });

    $(document).on("click", ".spp-bulk-append-preview-btn", function () {
        if (!sppAppendSelectedTargets().length) {
            $("#spp_bulk_append_preview").text("Select at least one row.");
            return;
        }
        sppAppendInvalidatePreview();
        sppAppendSetBusy(true);
        $.ajax({
            url: ajaxurl,
            type: "post",
            dataType: "json",
            data: sppAppendRequestData("preview")
        }).done(function (response) {
            if (!response || !response.success) {
                $("#spp_bulk_append_preview").text("Split Pay could not preview these rows. Nothing was changed.");
                return;
            }
            sppAppendPreview = response.data;
            sppAppendRenderPreview(response.data);
        }).fail(function (xhr) {
            $("#spp_bulk_append_preview").text(sppAppendErrorMessage(xhr));
        }).always(function () {
            sppAppendSetBusy(false);
            $(".spp-bulk-append-apply-btn").prop("disabled", !sppAppendCanApply());
        });
    });

    $(document).on("click", ".spp-bulk-append-apply-btn", function () {
        if (!sppAppendCanApply()) {
            return;
        }
        sppAppendSetBusy(true);
        $.ajax({
            url: ajaxurl,
            type: "post",
            dataType: "json",
            data: sppAppendRequestData("apply")
        }).done(function (response) {
            if (!response || !response.success) {
                sppAppendInvalidatePreview();
                $("#spp_bulk_append_preview").text("Split Pay could not apply the append. Nothing was changed.");
                return;
            }
            $("#spp_bulk_append_preview").text(response.data.message);
            sppAppendCloseModal();
            var refreshQuery = sppBulkCloneQuery(sppAppendQuerySnapshot);
            var $staleForm = $("#bulk-editor-save");
            sppAppendRefreshInFlight = true;
            var refreshRequest = refreshQuery
                ? fetch_bulk_editor_search_result(refreshQuery.search_type, refreshQuery.paged, refreshQuery)
                : null;
            if (!refreshRequest || typeof refreshRequest.always !== "function") {
                sppAppendRefreshInFlight = false;
                $staleForm.data("spp-stale", true);
                window.alert("The recipient was added. Run the search again before using Save Changes.");
                return;
            }
            refreshRequest.done(function (refreshResponse) {
                if (!refreshResponse || refreshResponse.success !== true || !refreshResponse.data || typeof refreshResponse.data.data !== "string") {
                    $staleForm.data("spp-stale", true);
                    window.alert("The recipient was added, but the results could not be refreshed. Run the search again before using Save Changes.");
                } else {
                    sppAppendFocusRefreshedResults();
                }
            }).fail(function () {
                $staleForm.data("spp-stale", true);
                window.alert("The recipient was added, but the results could not be refreshed. Run the search again before using Save Changes.");
            }).always(function () {
                sppAppendRefreshInFlight = false;
            });
        }).fail(function (xhr) {
            var message = sppAppendErrorMessage(xhr);
            sppAppendInvalidatePreview();
            $("#spp_bulk_append_preview").text(message);
        }).always(function () {
            sppAppendSetBusy(false);
            $(".spp-bulk-append-apply-btn").prop("disabled", !sppAppendCanApply());
        });
    });


    $(document).on("click", ".transfer_type_modal_open", function () {
        $("#account_transfer_type_modal_id").show();
        $("#bulk_transfer_type").focus();
    });
    $(document).on("click", ".close_account_transfer_type_modal_btn, .transfer_type_cancel_change_btn", function () {
        $("#account_transfer_type_modal_id").hide();
    });

    $(document).on("click", ".transfer_type_apply_change_btn", function () {
        $(".sps-modal-footer .popup-loader").show();
        $(".transfer_type_apply_change_btn").hide();
        setTimeout(function () {
            var bulk_transfer_type = $("#bulk_transfer_type").val();
            $(".bsd_spscwt_type").val(bulk_transfer_type);
            $('.prod_selected_tt_btns .edit-form-ok-btn', document).trigger("click");

            $("#connect_stripe_account_modal_id").hide();
            $(".sps-modal-footer .popup-loader").hide();
            $("#account_transfer_type_modal_id").hide();
            $(".transfer_type_apply_change_btn").show();
            is_bulk_edited = true;
        }, 1000);


    });

    window.onclick = function (event) {
        if (event.target == $("#account_transfer_type_modal_id")[0]) {
            $("#account_transfer_type_modal_id").hide();
        }
    }

    $(document).on("click", ".value_modal_open", function () {
        $("#account_transfer_value_modal_id").show();
        $("#bulk_transfer_value").focus();
    });
    $(document).on("click", ".close_account_transfer_value_modal_btn, .transfer_value_cancel_change_btn", function () {
        $("#account_transfer_value_modal_id").hide();
    });

    $(document).on("click", ".transfer_value_apply_change_btn", function () {
        $(".sps-modal-footer .popup-loader").show();
        $(".transfer_value_apply_change_btn").hide();
        setTimeout(function () {
            var bulk_transfer_value = $("#bulk_transfer_value").val();

            $(".prod_tv_td_wrapper.edit-item-parent").each(function (index, element) {


                var selected_tt_value_wrapper = $(element).children(".selected_tt_value_wrapper");
                let connected_account_index = $(selected_tt_value_wrapper).attr("data-connected_account_index");
                if ($("#bsd_spscwt_type_" + connected_account_index).length) {
                    let selected_tt = $("#bsd_spscwt_type_" + connected_account_index + " option:selected").val();
                    $(".bsd_spscwtp_input, .bsd_spscwt_amount").addClass("bsd_hidden");
                    if (selected_tt == "percentage") {

                        $("#bsd_split_pay_stripe_connect_woo_transfer_percentage_" + connected_account_index).val(bulk_transfer_value);
                        $("#bsd_split_pay_stripe_connect_woo_transfer_percentage_" + connected_account_index).removeClass("bsd_hidden");
                    } else if (selected_tt == "amount") {
                        $("#bsd_spscwt_amount_" + connected_account_index).val(bulk_transfer_value);
                        $("#bsd_spscwt_amount_" + connected_account_index).removeClass("bsd_hidden");
                    } else if (selected_tt == "") {
                        $("#bsd_split_pay_stripe_connect_woo_transfer_percentage_" + connected_account_index).val(bulk_transfer_value);
                        $("#bsd_spscwt_amount_" + connected_account_index).val(bulk_transfer_value);
                    }
                }
            });

            $(".prod_tv_td_wrapper .selected_transfer_value_wrapper").html(bulk_transfer_value);
            $('.prod_tv_btns .edit-form-ok-btn', document).trigger("click");
            $("#account_transfer_value_modal_id").hide();
            $(".sps-modal-footer .popup-loader").hide();
            $(".transfer_value_apply_change_btn").show();

            is_bulk_edited = true;
        }, 1000);

    });

    window.onclick = function (event) {
        if (event.target == $("#account_transfer_value_modal_id")[0]) {
            $("#account_transfer_value_modal_id").hide();
        }
    }

    $(document).on("click", ".shipping_transfer_type_modal_open", function () {
        $("#shipping_transfer_type_modal_id").show();
        $("#shipping_bulk_transfer_type").focus();
    });
    $(document).on("click", ".close_shipping_transfer_type_modal_btn, .shipping_transfer_type_cancel_change_btn", function () {
        $("#shipping_transfer_type_modal_id").hide();
    });

    $(document).on("click", ".shipping_transfer_type_apply_change_btn", function () {
        $(".sps-modal-footer .popup-loader").show();
        $(".shipping_transfer_type_apply_change_btn").hide();
        setTimeout(function () {
            var shipping_bulk_transfer_type = $("#shipping_bulk_transfer_type").val();


            $(".bsd_spscwt_shipping_type").val(shipping_bulk_transfer_type);
            $(".prod_selected_st_td_wrapper .selected_shipping_type_wrapper").html(shipping_bulk_transfer_type);
            $('.prod_selected_st_btns .edit-form-ok-btn', document).trigger("click");
            $("#shipping_transfer_type_modal_id").hide();
            $(".sps-modal-footer .popup-loader").hide();
            $(".shipping_transfer_type_apply_change_btn").show();
            is_bulk_edited = true;
        }, 1000);

    });

    window.onclick = function (event) {
        if (event.target == $("#shipping_transfer_type_modal_id")[0]) {
            $("#shipping_transfer_type_modal_id").hide();
        }
    }

    $(document).on("click", ".shipping_transfer_value_modal_open", function () {
        $("#shipping_transfer_value_modal_id").show();
        $("#shipping_bulk_transfer_value").focus();
    });
    $(document).on("click", ".close_shipping_transfer_value_modal_btn, .shipping_transfer_value_cancel_change_btn", function () {
        $("#shipping_transfer_value_modal_id").hide();
    });

    $(document).on("click", ".shipping_transfer_value_apply_change_btn", function () {

        $(".sps-modal-footer .popup-loader").show();
        $(".shipping_transfer_value_apply_change_btn").hide();
        setTimeout(function () {
            var shipping_bulk_transfer_value = $("#shipping_bulk_transfer_value").val();



            $(".prod_stv_td_wrapper.edit-item-parent").each(function (index, element) {


                var selected_stv_value_wrapper = $(element).children(".selected_stv_value_wrapper");
                let connected_account_index = $(selected_stv_value_wrapper).attr("data-connected_account_index");
                if ($("#bsd_spscwt_shipping_type_" + connected_account_index).length) {
                    let selected_tt = $("#bsd_spscwt_shipping_type_" + connected_account_index + " option:selected").val();
                    $(".bsd_spscwtp_shipping_input, .bsd_spscwt_shipping_amount").addClass("bsd_hidden");
                    if (selected_tt == "percentage") {

                        $("#bsd_prod_shipping_percentage_" + connected_account_index).val(shipping_bulk_transfer_value);
                        $("#bsd_prod_shipping_percentage_" + connected_account_index).removeClass("bsd_hidden");
                    } else if (selected_tt == "amount") {
                        $("#bsd_prod_shipping_amount_" + connected_account_index).val(shipping_bulk_transfer_value);
                        $("#bsd_prod_shipping_amount_" + connected_account_index).removeClass("bsd_hidden");
                    } else if (selected_tt == "") {
                        $("#bsd_prod_shipping_percentage_" + connected_account_index).val(shipping_bulk_transfer_value);
                        $("#bsd_prod_shipping_amount_" + connected_account_index).val(shipping_bulk_transfer_value);
                    }
                }
            });

            $(".prod_stv_td_wrapper .selected_shipping_digit_wrapper").html(shipping_bulk_transfer_value);
            $('.prod_stv_btns .edit-form-ok-btn', document).trigger("click");
            $("#shipping_transfer_value_modal_id").hide();
            $(".sps-modal-footer .popup-loader").hide();
            $(".shipping_transfer_value_apply_change_btn").show();
            is_bulk_edited = true;
        }, 1000);

    });

    window.onclick = function (event) {
        if (event.target == $("#shipping_transfer_value_modal_id")[0]) {
            $("#shipping_transfer_value_modal_id").hide();
        }
    }


    /* -------------------------------------------------------------------------
     * Accessibility (3.7.5 / A11Y-014): dependency-free focus-trap for the bulk
     * editor modals (.sps-modal). Each modal is shown/hidden by the handlers
     * above; this block is purely additive — it never opens or closes a modal
     * itself, it only manages keyboard focus while one is open so the dialog is
     * usable without a mouse and meets WCAG 2.4.3 (Focus Order) / 2.1.2 (No
     * Keyboard Trap, in the "you can always Escape" sense):
     *   - On open: remember the element that had focus (the trigger) and move
     *     focus to the first focusable control inside the modal.
     *   - Tab / Shift+Tab: cycle within the modal (wrap at the ends) so focus
     *     can never leave the dialog while it is open.
     *   - Escape: close the modal and return focus to the trigger.
     *   - On close by any path (X, Cancel, Apply, backdrop, Escape): restore
     *     focus to the trigger element.
     * One small reusable trap is wired to every .sps-modal; the primary dialog
     * is #connect_stripe_account_modal_id (the bulk "Connected Stripe Account"
     * editor). No external library, no markup the partial doesn't already ship.
     * --------------------------------------------------------------------- */
    // Leading semicolon: the preceding `window.onclick = function(){…}` block
    // ships without a trailing semicolon, so this guards against ASI folding
    // the IIFE into a call on that assignment's value.
    ;(function () {
        var FOCUSABLE = 'a[href], area[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
        var sppModalTrigger = null;

        function sppVisibleModal() {
            var $m = $('.sps-modal:visible').first();
            return $m.length ? $m : null;
        }

        function sppFocusable($modal) {
            return $modal.find(FOCUSABLE).filter(':visible');
        }

        function sppRestoreFocus() {
            if (sppModalTrigger && typeof sppModalTrigger.focus === 'function') {
                sppModalTrigger.focus();
            }
            sppModalTrigger = null;
        }

        // Remember the trigger and focus the first control when any modal opens.
        // The *_modal_open handlers above already call .show() + .focus() on a
        // specific field; we run after them (same click) to seed the trap and,
        // if that field wasn't focusable for some reason, focus the first one.
        $(document).on('click', '.connect_stripe_account_modal_open, .transfer_type_modal_open, .value_modal_open, .shipping_transfer_type_modal_open, .shipping_transfer_value_modal_open, .spp-bulk-append-open', function () {
            sppModalTrigger = this;
            // Defer to let the modal become visible, then ensure focus is inside.
            window.setTimeout(function () {
                var $modal = sppVisibleModal();
                if (!$modal) { return; }
                if (!$.contains($modal[0], document.activeElement)) {
                    var $f = sppFocusable($modal);
                    if ($f.length) { $f.first().trigger('focus'); }
                    else { $modal.trigger('focus'); }
                }
            }, 0);
        });

        // Restore focus to the trigger whenever a modal is dismissed via its
        // own close/cancel controls (the click also runs the .hide() handlers
        // above). Apply buttons hide the modal after a timeout, so restore there
        // too once it is actually hidden.
        $(document).on('click', '.close_connect_stripe_account_modal_btn, .cancel_change_btn, .close_account_transfer_type_modal_btn, .transfer_type_cancel_change_btn, .close_account_transfer_value_modal_btn, .transfer_value_cancel_change_btn, .close_shipping_transfer_type_modal_btn, .shipping_transfer_type_cancel_change_btn, .close_shipping_transfer_value_modal_btn, .shipping_transfer_value_cancel_change_btn, .spp-bulk-append-close', function () {
            sppRestoreFocus();
        });
        $(document).on('spp:modal-closed', '#spp_bulk_append_modal', function () {
            sppRestoreFocus();
        });

        // Tab containment + Escape, only while a modal is open.
        $(document).on('keydown', function (e) {
            var $modal = sppVisibleModal();
            if (!$modal) { return; }

            if (e.key === 'Escape' || e.keyCode === 27) {
                if ($modal.is('#spp_bulk_append_modal') && sppAppendInFlight) {
                    e.preventDefault();
                    return;
                }
                $modal.hide();
                sppRestoreFocus();
                e.preventDefault();
                return;
            }

            if (e.key === 'Tab' || e.keyCode === 9) {
                var $f = sppFocusable($modal);
                if (!$f.length) {
                    // Nothing focusable inside: keep focus on the dialog itself.
                    $modal.trigger('focus');
                    e.preventDefault();
                    return;
                }
                var first = $f.first()[0];
                var last = $f.last()[0];
                var active = document.activeElement;

                if (e.shiftKey) {
                    if (active === first || !$.contains($modal[0], active)) {
                        last.focus();
                        e.preventDefault();
                    }
                } else {
                    if (active === last || !$.contains($modal[0], active)) {
                        first.focus();
                        e.preventDefault();
                    }
                }
            }
        });
    })();


    set_select2();
    /** Bulk editor js start. */
    $(document).on("click", ".edit-item", function () {
        // Close any previously opened edit-form
        $('.edit-form', document).removeClass("open-edit-item");
        // Open the clicked edit-form
        $(this).next('.edit-form').addClass("open-edit-item");
    });

    $(document).on("click", ".edit-item-parent", function (e) {
        if (
            $(e.target).hasClass("edit-item-parent") ||
            $(e.target).hasClass("selected_account_id_wrapper") ||
            $(e.target).hasClass("selecte_tt_wrapper") ||
            $(e.target).hasClass("selected_transfer_value_wrapper") ||
            $(e.target).hasClass("selected_shipping_type_wrapper") ||
            $(e.target).hasClass("selected_shipping_digit_wrapper")
        ) {
            // Close any previously opened edit-form
            $('.edit-form', document).removeClass("open-edit-item");
            // Open the clicked edit-form
            $(this).children('.edit-form').addClass("open-edit-item");
        }

    });
    $(document).on("keyup", function (e) {

        if (e.key === "Escape") {
            $('.edit-form', document).removeClass("open-edit-item");
        }
        if (e.keyCode === 13) {
            $('.open-edit-item .edit-form-ok-btn', document).trigger("click");
        }
    });
    $(document).on("click", ".edit-form-cancle-btn", function () {
        $('.edit-form', document).removeClass("open-edit-item");
    });

    /* $(document).on("focusout", "tr td select,tr td input", function (e) {
        $(this).parents("td").next("td").children(".edit-item").trigger("click");
        $('.open-edit-item select, .open-edit-item input', document).focus();
    }); */

    $(document).on("click", ".select_account_btns .edit-form-ok-btn", function () {
        let td_parent = $(this).parents(".select_account_td_wrapper");
        let selected_account = $(td_parent).find(".sspscwsca_select option:selected").val();
        $('.edit-form', document).removeClass("open-edit-item");
        $(".selected_account_id_wrapper", td_parent).html(selected_account);
        $(td_parent).addClass("edited_fields");
    });

    $(document).on("click", ".prod_selected_tt_btns .edit-form-ok-btn", function () {
        let td_parent = $(this).parents(".prod_selected_tt_td_wrapper");
        let selected_val = $(td_parent).find(".bsd_spscwt_type option:selected").val();
        $('.edit-form', document).removeClass("open-edit-item");
        let display_selected_val = "";
        if (selected_val == "percentage") {
            display_selected_val = "Percentage";
        } else if (selected_val == "amount") {
            display_selected_val = "Fixed Amount";
        }
        $(".selecte_tt_wrapper", td_parent).html(display_selected_val);
        $(td_parent).addClass("edited_fields");
    });
    $(document).on("click", ".selected_tt_value_wrapper", function () {
        let connected_account_index = $(this).attr("data-connected_account_index");
        if ($("#bsd_spscwt_type_" + connected_account_index).length) {
            let selected_tt = $("#bsd_spscwt_type_" + connected_account_index + " option:selected").val();
            $(".bsd_spscwtp_input, .bsd_spscwt_amount").addClass("bsd_hidden");
            if (selected_tt == "percentage") {
                $("#bsd_split_pay_stripe_connect_woo_transfer_percentage_" + connected_account_index).removeClass("bsd_hidden");
            } else {
                $("#bsd_spscwt_amount_" + connected_account_index).removeClass("bsd_hidden");
            }
        }
    });

    $(document).on("click", ".prod_tv_td_wrapper.edit-item-parent", function () {
        var selected_tt_value_wrapper = $(this).children(".selected_tt_value_wrapper");
        let connected_account_index = $(selected_tt_value_wrapper).attr("data-connected_account_index");
        if ($("#bsd_spscwt_type_" + connected_account_index).length) {
            let selected_tt = $("#bsd_spscwt_type_" + connected_account_index + " option:selected").val();
            $(".bsd_spscwtp_input, .bsd_spscwt_amount").addClass("bsd_hidden");
            if (selected_tt == "percentage") {
                $("#bsd_split_pay_stripe_connect_woo_transfer_percentage_" + connected_account_index).removeClass("bsd_hidden");
            } else {
                $("#bsd_spscwt_amount_" + connected_account_index).removeClass("bsd_hidden");
            }
        }
    });


    $(document).on("click", ".prod_tv_btns .edit-form-ok-btn", function () {
        let td_parent = $(this).parents(".prod_tv_td_wrapper");
        let selected_val = $(td_parent).find(".edit-form input[type=number]:not(.bsd_hidden)").val();
        $('.edit-form', document).removeClass("open-edit-item");

        $(".selected_transfer_value_wrapper", td_parent).html(selected_val);
        $(td_parent).addClass("edited_fields");
    });

    $(document).on("click", "#sync_webhooks", function () {

	        var data = {
	            action: "sync_webhooks",
	            security: bsd_admin_plugin_vars.sync_webhook_nonce
	        };
        $.ajax({
            url: bsd_admin_plugin_vars.ajax_url,
            type: "post",
            data: data,
            beforeSend: function () {
                $("#sync_webhooks .bsd_loader").show();
                $("#sync_webhooks").addClass("disabled");
            },
            success: function (response) {
                if (response.success) {

                    if (response.data.error_messages.test_mode && response.data.error_messages.test_mode.length) {
                        $(".webhook_response_status_upate td .test_mode_message_wrapper").html("");
                        response.data.error_messages.test_mode.forEach(element => {
                            $(".webhook_response_status_upate td .test_mode_message_wrapper").append("❌ Test " + element + "<br/>");
                        });
                    }
                    if (response.data.error_messages.live_mode && response.data.error_messages.live_mode.length) {
                        $(".webhook_response_status_upate td .live_mode_message_wrapper").html("");
                        response.data.error_messages.live_mode.forEach(element => {
                            $(".webhook_response_status_upate td .live_mode_message_wrapper").append("❌ Live " + element + "<br/>");
                        });
                    }


                    if (response.data.successes.test_mode && response.data.successes.test_mode.length) {
                        $(".webhook_response_status_upate td .test_mode_message_wrapper").html("");
                        $(".webhook_response_status_upate td .test_mode_message_wrapper").html("✅ Test Mode Webhook Configured");
                    }
                    if (response.data.successes.live_mode && response.data.successes.live_mode.length) {
                        $(".webhook_response_status_upate td .live_mode_message_wrapper").html("");
                        $(".webhook_response_status_upate td .live_mode_message_wrapper").html("✅ Live Mode Webhook Configured");
                    }

                }

                $(".webhook_response_status_upate").removeClass("bsd_hidden");
                $("#sync_webhooks .bsd_loader").hide();
                $("#sync_webhooks").removeClass("disabled");
            }
        });

    });

    $(document).on("click", ".prod_selected_st_btns .edit-form-ok-btn", function () {
        let td_parent = $(this).parents(".prod_selected_st_td_wrapper");
        let selected_val = $(td_parent).find(".bsd_spscwt_shipping_type option:selected").val();
        $('.edit-form', document).removeClass("open-edit-item");
        let display_selected_val = "";
        if (selected_val == "percentage") {
            display_selected_val = "Percentage";
        } else if (selected_val == "amount") {
            display_selected_val = "Fixed Amount";
        }
        $(".selected_shipping_type_wrapper", td_parent).html(display_selected_val);
        $(td_parent).addClass("edited_fields");
    });

    $(document).on("click", ".prod_stv_btns .edit-form-ok-btn", function () {
        let td_parent = $(this).parents(".prod_stv_td_wrapper");
        let selected_val = $(td_parent).find(".edit-form input[type=number]:not(.bsd_hidden)").val();
        $('.edit-form', document).removeClass("open-edit-item");

        $(".selected_shipping_digit_wrapper", td_parent).html(selected_val);
        $(td_parent).addClass("edited_fields");
    });

    $(document).on("click", ".selected_stv_value_wrapper", function () {
        let connected_account_index = $(this).attr("data-connected_account_index");

        if ($("#bsd_spscwt_shipping_type_" + connected_account_index).length) {
            let selected_tt = $("#bsd_spscwt_shipping_type_" + connected_account_index + " option:selected", document).val();
            $(".bsd_spscwtp_shipping_input, .bsd_spscwt_shipping_amount ").addClass("bsd_hidden");
            if (selected_tt == "percentage") {
                $("#bsd_prod_shipping_percentage_" + connected_account_index).removeClass("bsd_hidden");
            } else {
                $("#bsd_prod_shipping_amount_" + connected_account_index).removeClass("bsd_hidden");
            }
        }
    });



    $(document).on("submit", "#bulk-editor-save", function (e) {
        e.preventDefault(); // avoid to execute the actual submit of the form.
        if (sppBulkSaveInFlight || sppAppendInFlight || sppAppendRefreshInFlight) {
            window.alert("Wait for the current Split Pay update to finish before saving.");
            return;
        }
        if ($("#bulk-editor-save").data("spp-stale")) {
            window.alert("These results are out of date. Run the search again before using Save Changes.");
            return;
        }
        // Inactive numeric fields can retain old values (for example 108.25 in
        // the hidden percentage field of a fixed-amount row). Validate only the
        // selected transfer type, and expose an invalid editor before reporting it.
        var bulkForm = this;
        var invalidField = null;
        $(bulkForm).find("input[type=number]").each(function () {
            var field = String(this.name || "").match(/^(_stripe_connect_split_pay_transfer_percentage|_bsd_spscwt_product_amount|bsd_prod_shipping_percentage|bsd_prod_shipping_amount)(\[\d+\]\[\d+\])$/);
            if (!field) { return; }
            var shipping = field[1].indexOf("bsd_prod_shipping_") === 0;
            var typeName = (shipping ? "bsd_spscwt_shipping_type" : "_bsd_spscwt_product_type") + field[2];
            var typeField = bulkForm.elements.namedItem(typeName);
            var expectedType = field[1].indexOf("percentage") !== -1 ? "percentage" : "amount";
            if (typeField && typeField.value === expectedType && !this.checkValidity()) {
                invalidField = this;
                return false;
            }
        });
        if (invalidField) {
            $(invalidField).removeClass("bsd_hidden").closest(".edit-form").addClass("open-edit-item");
            $(invalidField).closest(".field_percentage, .field_amount").removeClass("hide");
            invalidField.reportValidity();
            return;
        }
        var sppBulkSaveQuerySnapshot = sppBulkCloneQuery(sppBulkRenderedQuery);
        $(".result-loader", document).css("display", "flex");


        let account_array = [];
        $("input[name^='product_type[']").each(function (index, value) {

            const name = $(value).attr('name');
            // Use regex to extract the ID between brackets
            const match = name.match(/product_type\[(\d+)\]/);

            if (match && match[1]) {
                const id = match[1];


                account_array[id] = {};
                account_array[id]["product_id"] = id;
                account_array[id]["product_type"] = $(value).val();
                if ($("select[name^='_bsd_spscwt_product_connected_account[" + id + "]").length) {
                    account_array[id]["connected_account"] = {};
                    $("select[name^='_bsd_spscwt_product_connected_account[" + id + "]").each(function (caIndex, caValue) {

                        account_array[id]["connected_account"][caIndex] = $(caValue).val();
                    });
                }
                if ($("select[name^='_bsd_spscwt_product_type[" + id + "]").length) {
                    account_array[id]["transfer_type"] = {};
                    $("select[name^='_bsd_spscwt_product_type[" + id + "]").each(function (caIndex, caValue) {
                        account_array[id]["transfer_type"][caIndex] = $(caValue).val();
                    });
                }
                if ($("input[name^='_stripe_connect_split_pay_transfer_percentage[" + id + "]").length) {
                    account_array[id]["transfer_type_percentage"] = {};
                    $("input[name^='_stripe_connect_split_pay_transfer_percentage[" + id + "]").each(function (caIndex, caValue) {
                        account_array[id]["transfer_type_percentage"][caIndex] = $.trim($(caValue).val());
                    });
                }
                if ($("input[name^='_bsd_spscwt_product_amount[" + id + "]").length) {
                    account_array[id]["transfer_type_amount"] = {};
                    $("input[name^='_bsd_spscwt_product_amount[" + id + "]").each(function (caIndex, caValue) {
                        account_array[id]["transfer_type_amount"][caIndex] = $.trim($(caValue).val());
                    });
                }

                if ($("select[name^='bsd_spscwt_shipping_type[" + id + "]").length) {
                    account_array[id]["shipping_transfer_type"] = {};
                    $("select[name^='bsd_spscwt_shipping_type[" + id + "]").each(function (caIndex, caValue) {
                        account_array[id]["shipping_transfer_type"][caIndex] = $(caValue).val();
                    });
                }
                if ($("input[name^='bsd_prod_shipping_percentage[" + id + "]").length) {
                    account_array[id]["shipping_transfer_percentage"] = {};
                    $("input[name^='bsd_prod_shipping_percentage[" + id + "]").each(function (caIndex, caValue) {
                        account_array[id]["shipping_transfer_percentage"][caIndex] = $.trim($(caValue).val());
                    });
                }
                if ($("input[name^='bsd_prod_shipping_amount[" + id + "]").length) {
                    account_array[id]["shipping_transfer_amount"] = {};
                    $("input[name^='bsd_prod_shipping_amount[" + id + "]").each(function (caIndex, caValue) {
                        account_array[id]["shipping_transfer_amount"][caIndex] = $.trim($(caValue).val());
                    });
                }



            }


        });

        // console.log(account_array);
        let definedElements = account_array.filter(element => element !== undefined);
        const batchSize = 100;
        let batches = [];
        for (let i = 0; i < definedElements.length; i += batchSize) {
            batches.push(definedElements.slice(i, i + batchSize));
        }


        if (batches.length) {
            var batch_failed = false;
            var batch_error_message = "";
            sppBulkSaveInFlight = true;

            function finishBulkSave() {
                sppBulkSaveInFlight = false;
                $(".result-loader", document).hide();
                if (!batch_failed) {
                    var refreshQuery = sppBulkCloneQuery(sppBulkSaveQuerySnapshot);
                    if (refreshQuery) {
                        fetch_bulk_editor_search_result(refreshQuery.search_type, refreshQuery.paged, refreshQuery);
                    } else {
                        var page_num = parseInt($(".pagination .current").first().text(), 10);
                        fetch_bulk_editor_search_result(bulk_editor_which_btn_clicked, Number.isFinite(page_num) && page_num > 0 ? page_num : 1);
                    }
                    is_bulk_edited = false;
                    $("#bulk-editor-save").data("spp-unsaved", false);
                } else {
                    window.alert(batch_error_message || "Split Pay stopped saving because one batch could not be verified. Some earlier rows may already be saved; reload the Bulk Editor before trying again.");
                }
            }

            function sendNextBatch(batchIndex) {
                if (batchIndex >= batches.length) {
                    finishBulkSave();
                    return;
                }
                var batch = batches[batchIndex];
                batch.push({
                    "security": bsd_admin_plugin_vars.security,
                    "generation": String($("#spp_bulk_product_settings_generation").val() || "")
                });
                let jsonData = JSON.stringify(batch);
                $.ajax({
                    type: "POST",
                    url: ajaxurl + "?action=save_product_bulk_edit",
                    // async: false,
                    contentType: "application/json; charset=utf-8",
                    data: jsonData, // serializes the form's elements.
                    beforeSend: function () {
                        $(".result-loader", document).css("display", "flex");
                    },
					success: function (data) {
						if (!data || data.success !== true || typeof data.generation !== "string" || data.generation === "") {
							batch_failed = true;
							batch_error_message = data && data.message ? data.message : "Split Pay could not verify this batch. Some earlier rows may already be saved; reload the Bulk Editor before trying again.";
						} else {
							$("#spp_bulk_product_settings_generation").val(data.generation);
						}
					},
					error: function (xhr) {
						batch_failed = true;
						batch_error_message = xhr && xhr.responseJSON && xhr.responseJSON.message
							? xhr.responseJSON.message
							: "Split Pay could not verify this batch. Some earlier rows may already be saved; reload the Bulk Editor before trying again.";
					},
					complete: function () {
						if (batch_failed) {
							finishBulkSave();
						} else {
							sendNextBatch(batchIndex + 1);
						}
					}
                });
            }

            sendNextBatch(0);

        }



    });

    /** Bulk editor js end. */

    window.current_page = 2;
    $("#sync_accounts_btn").on("click", function () {
        fetch_account_ajax();
        $("#sync_btn_text").hide();
        $("#sync_accounts_btn .bsd_loader").show();
        $("#sync_accounts_btn").addClass("disabled");

    });

    $("#csync_accounts_btn").on("click", function () {
        if ( ! confirm( 'Are you sure you want to clear all synced Stripe account data? This will remove all connected accounts from the plugin and cannot be undone.' ) ) {
            return;
        }
        clear_accounts_ajax();
        $("#csync_btn_text").hide();
        $("#csync_accounts_btn .bsd_loader").show();
        $("#csync_accounts_btn").addClass("disabled");

    });



    $("#_bsd_spscwt_product_type").on("change", function () {
        var selected_type = $(this).val();
        if (selected_type == "amount") {
            $(".bsd_scsptp").hide();
            $(".bsd_spscwt_product_amount").show();

        } else {
            $(".bsd_spscwt_product_amount").hide();
            $(".bsd_scsptp").show();
        }
    });

    $(document).on("change", "._bsd_spscwt_product_type", function () {
        var selected_type = $(this).val();
        if (selected_type == "amount") {
            $(this).parent().siblings(".bsd_scsptp").hide();
            $(this).parent().siblings(".bsd_spscwt_product_amount").show();

        } else {
            $(this).parent().siblings(".bsd_spscwt_product_amount").hide();
            $(this).parent().siblings(".bsd_scsptp").show();
        }
    });

    $("#vendor_onboading").on("change", function () {
        if ($(this).is(":checked")) {
            $(".show_td_cb_row").removeClass("bsd_hidden");
        } else {
            $(".show_td_cb_row").addClass("bsd_hidden");
            $(".show_td_rows").addClass("bsd_hidden");
            $("#enable_title_description").prop("checked", false);
        }
    });

    $("#enable_title_description").on("change", function () {
        if ($(this).is(":checked")) {
            $(".show_td_rows").removeClass("bsd_hidden");
        } else {
            $(".show_td_rows").addClass("bsd_hidden");
        }
    });



    /* Transfer-percentage validation (3.7.2).
     *
     * Prior versions used blocking native alert()/confirm() popups when the
     * aggregate of configured percentages crossed 97% or 100%. Dismissing
     * the confirm aborted the save, which blocked legitimate account-per-
     * product workflows (where each connected account is intentionally set
     * to 100% of its own payment routing — see customer report from Sand
     * Dragon Media, May 2026, and Shortcut sc-7166 for the 3.7.3 math fix).
     *
     * The 3.7.2 behavior:
     *   * Never block save with a popup or modal.
     *   * If a threshold is crossed, attach a hidden input describing the
     *     condition; PHP picks it up in admin_init and stashes a per-user
     *     transient that admin_notices renders once as a dismissible
     *     notice-warning (>97%) or notice-error (>100%).
     *   * Receiver: includes/admin/spp-validation-notices.php.
     */

    function bsdSppAttachValidationFlag($form, payload) {
        $form.find('input[name="bsd_spscwa_high_total_warning"]').remove();
        $form.append($('<input>', {
            type:  'hidden',
            name:  'bsd_spscwa_high_total_warning',
            value: JSON.stringify(payload)
        }));
    }

    function bsdSppSeverityFor(total) {
        if (total > 100) { return 'error'; }
        if (total > 97)  { return 'warning'; }
        return null;
    }

    /* Dashboard form: Global Shipping rows + Global Transfer rows on the
     * Split Pay settings page. Validates each bucket independently and
     * surfaces whichever threshold is more severe. */
    $("#bsd-split-pay-stripe-connect-woo-settings form").on("submit", function () {
        var $form = $(this);

        var ship_total = 0;
        $(".bsd_shipping_type").each(function (index) {
            if ($(this).val() == 'percentage') {
                ship_total += Number($("#bsd_global_shipping_percentage_" + index).val()) || 0;
            }
        });

        var prod_total = 0;
        $(".bsd_spscwt_type:not(.bsd_shipping_type)").each(function (index) {
            if ($(this).val() == 'percentage') {
                prod_total += Number($("#bsd_split_pay_stripe_connect_woo_transfer_percentage_" + index).val()) || 0;
            }
        });

        var prod_sev = bsdSppSeverityFor(prod_total);
        var ship_sev = bsdSppSeverityFor(ship_total);

        /* Prefer product-bucket payload when both fire — it's the more
         * commonly-misconfigured one. Error severity outranks warning. */
        var payload = null;
        if (prod_sev === 'error' || (prod_sev && ship_sev !== 'error')) {
            payload = { context: 'global', total: prod_total, severity: prod_sev };
        } else if (ship_sev) {
            payload = { context: 'global_shipping', total: ship_total, severity: ship_sev };
        }
        if (payload) {
            bsdSppAttachValidationFlag($form, payload);
        }

        /* Always allow save — the notice ships as a dismissible admin_notices
         * on the next page render via spp-validation-notices.php. */
        return true;
    });

    /* Prevent two native Settings API submissions from racing when Save
     * Changes is clicked repeatedly. Keep this deliberately scoped to the two
     * settings groups covered by the shared dashboard form; the legacy key
     * form and product editor retain their existing behavior. */
    var bsdSppSubmitOnceGroups = {
        bsd_scsp_options_main: true,
        spp_vendor_options: true
    };

    function bsdSppSubmitOnceForms() {
        return $("#bsd-split-pay-stripe-connect-woo-settings form").filter(function () {
            var optionPage = $(this).find('input[name="option_page"]').val();
            return bsdSppSubmitOnceGroups[optionPage] === true;
        });
    }

    function bsdSppRestoreSubmitControls($form) {
        if (!$form.data("bsdSppSubmitPending")) {
            return;
        }

        var formAriaBusy = $form.data("bsdSppPreviousAriaBusy");
        $form.removeData("bsdSppSubmitPending bsdSppPreviousAriaBusy");
        if (formAriaBusy === null) {
            $form.removeAttr("aria-busy");
        } else {
            $form.attr("aria-busy", formAriaBusy);
        }

        $form.find(":submit").each(function () {
            var $control = $(this);
            var controlAriaBusy = $control.data("bsdSppPreviousAriaBusy");
            $control.prop("disabled", $control.data("bsdSppWasDisabled") === true);
            $control.removeData("bsdSppWasDisabled bsdSppPreviousAriaBusy");
            if (controlAriaBusy === null) {
                $control.removeAttr("aria-busy");
            } else {
                $control.attr("aria-busy", controlAriaBusy);
            }
        });
    }

    bsdSppSubmitOnceForms().on("submit.sppSubmitOnce", function (event) {
        var $form = $(this);

        if ($form.data("bsdSppSubmitPending")) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return false;
        }

        if (event.isDefaultPrevented()) {
            return;
        }

        $form
            .data("bsdSppSubmitPending", true)
            .data("bsdSppPreviousAriaBusy", $form.attr("aria-busy") === undefined ? null : $form.attr("aria-busy"))
            .attr("aria-busy", "true");

        $form.find(":submit").each(function () {
            var $control = $(this);
            $control
                .data("bsdSppWasDisabled", $control.prop("disabled"))
                .data("bsdSppPreviousAriaBusy", $control.attr("aria-busy") === undefined ? null : $control.attr("aria-busy"))
                .prop("disabled", true)
                .attr("aria-busy", "true");
        });

        /* A later validator may cancel the event after this handler runs. */
        window.setTimeout(function () {
            if (event.isDefaultPrevented() ||
                (event.originalEvent && event.originalEvent.defaultPrevented)) {
                bsdSppRestoreSubmitControls($form);
            }
        }, 0);
    });

    /* A bfcache restore must never leave a returned form looking submitted. */
    $(window).on("pageshow.sppSubmitOnce", function () {
        bsdSppSubmitOnceForms().each(function () {
            bsdSppRestoreSubmitControls($(this));
        });
    });

    /* WC product-edit form: simple products only. Variable, grouped, and
     * external types render the per-variation table elsewhere and own
     * their own validation. */
    $(".post-type-product form#post").on("submit", function () {
        var $form        = $(this);
        var product_type = $("#product-type").val();
        if (product_type == "variable" || product_type == "grouped" || product_type == "external") {
            return true;
        }

        var pro_transfer_vals = 0;
        $(".bsd_spscwt_type").each(function () {
            if ($(this).val() != 'percentage') { return; }
            var lastword = String($(this).attr("id") || '').split("_").pop();
            pro_transfer_vals += Number($("#bsd_split_pay_stripe_connect_woo_transfer_percentage_" + lastword).val()) || 0;
        });

        var severity = bsdSppSeverityFor(pro_transfer_vals);
        if (severity) {
            bsdSppAttachValidationFlag($form, {
                context:  'product',
                total:    pro_transfer_vals,
                severity: severity
            });
        }

        /* Always allow save — see dashboard handler comment above. */
        return true;
    });




    /* Bulk editor */
    if ($(".pwbe-filter-select").length) {
        bsdSppInitBulkFilterSelect2();
        $(".product-fields").hide();
    }

    $(document).on("change", ".filter-name", function () {
        var filter_type = $(this).val();
        var data_id = $(this).attr("data-id");
        if (filter_type == 'categories') {
            $(".category-fields-" + data_id).show();
            $(".product-fields-" + data_id).hide();
        }
        if (filter_type == 'post_title' || filter_type == 'sku' || filter_type == 'pa') {
            $(".product-fields-" + data_id).show();
            $(".category-fields-" + data_id).hide();
        }
    });


    $(document).on("click", ".serach-btn", function () {
        fetch_bulk_editor_search_result("search");
        bulk_editor_which_btn_clicked = "search";
    });
    $(document).on("click", ".show-products-btn", function () {
        if ($(".find-minus.remove_more").length) {
            $(".find-minus.remove_more").each(function (ind, ele) {
                var data_id = $(ele).attr("data-id");
                $(".more-" + data_id).remove();
            });
        }
        $(".pro-filter-input").val("");

        $('.pwbe-filter-select').val("").trigger('change');
        fetch_bulk_editor_search_result("show-all");
        bulk_editor_which_btn_clicked = "show-all";
    });

    $(document).on("click", ".add_more", function () {
        var count_fil = $(this).attr("data-id");
        $.ajax({
            url: ajaxurl,
            type: 'post',
            dataType: 'json',
            data: {
                action: 'fetch_more_filter',
                count: count_fil,
                security: bsd_admin_plugin_vars.security
            },
            success: function (response) {
                if (response.data) {
                    var count2 = parseInt(count_fil) + 1;
                    $(".add_more").attr("data-id", count2 + 1);
                    $(".find-product-list__row-main").append(response.data);
                    bsdSppInitBulkFilterSelect2();
                    $("body .product-fields-" + count2).hide();
                }
            }
        });

    });

    $(document).on("click", ".remove_more", function () {
        var count = $(this).data("id");
        $(".more-" + count).remove();
    });

    // Capture before the legacy click handlers remove the row. Only an empty
    // table means "clear every recipient"; a partial removal must retain the
    // omission-safe marker so a truncated POST cannot erase the remaining rows.
    document.addEventListener("click", function (event) {
        var $target = $(event.target);
        var $simpleRemove = $target.closest(".bsd_connect_acc_id_table_simple_prod .remove_account");
        if ($simpleRemove.length) {
            var simpleRows = $simpleRemove.closest("table").find("tr[data-crow_index]").length;
            $("input[name='bsd_spp_product_accounts_touched']").val(simpleRows === 1 ? "1" : "0");
            return;
        }

        var $variationRemove = $target.closest(".remove_var_prod_account");
        if ($variationRemove.length) {
            var variationId = $variationRemove.attr("data-variable_id");
            var variationRows = $variationRemove.closest("table").find("tr[data-crow_index]").length;
            $("input[name='bsd_spp_variation_accounts_touched[" + variationId + "]']").val(variationRows === 1 ? "1" : "0");
            return;
        }

        if ($target.closest(".add_new_account_for_prod").length) {
            $("input[name='bsd_spp_product_accounts_touched']").val("0");
            return;
        }

        var $variationAdd = $target.closest(".add_new_account_for_var_prod");
        if ($variationAdd.length) {
            var $variationTable = $variationAdd.closest(".table-field-main-with-addbtn").find("table[data-variable_id]");
            var addedVariationId = $variationTable.attr("data-variable_id");
            $("input[name='bsd_spp_variation_accounts_touched[" + addedVariationId + "]']").val("0");
        }
    }, true);

    /* Pagination on bulk editor */
    $(document).on("click", ".pagination a.page-numbers", function (e) {
        e.preventDefault();
        var page_num = $(this).text();
        if (!$.isNumeric($(this).text())) {
            if ($(this).hasClass("next")) {
                var page_num = parseInt($(".pagination .current").html()) + 1;
            }
            if ($(this).hasClass("prev")) {
                var page_num = parseInt($(".pagination .current").html()) - 1;
            }
        }
        var renderedQuery = sppBulkCloneQuery(sppBulkRenderedQuery);
        if (renderedQuery) {
            fetch_bulk_editor_search_result(renderedQuery.search_type, page_num, renderedQuery);
        } else if (bulk_editor_which_btn_clicked === "show-all") {
            fetch_bulk_editor_search_result("show-all", page_num);
        } else {
            fetch_bulk_editor_search_result("search", page_num);
        }

    });

    /*
     * 3.7.5 a11y (WCAG 2.1 AA, 4.1.2 Name/Role/Value): the per-row transfer-type /
     * shipping-type / connected-account <select>s use dynamic per-row ids and have no
     * adjacent <label>, so they need an aria-label to expose an accessible name. The
     * server-rendered rows are labelled in PHP; rows added at runtime by the
     * "add new account" cloners (main.js) are not, so stamp any unlabelled SPP select
     * here — on load AND whenever the DOM changes. Labels are i18n-driven when the
     * localized strings are present, with an English fallback matching the existing
     * cloner markup.
     */
    (function () {
        var L = (window.bsd_admin_plugin_vars && bsd_admin_plugin_vars.a11y_labels) || {};
        var labelFor = function (el) {
            if (el.classList.contains("bsd_shipping_type") || el.classList.contains("bsd_spscwt_shipping_type")) {
                return L.shipping_transfer_type || "Global shipping transfer type";
            }
            if (el.classList.contains("bsd_spscwt_type")) {
                return L.transfer_type || "Transfer type";
            }
            if (el.classList.contains("sspscwsca_select") || el.classList.contains("sspscwsca_prod_select")) {
                return L.connected_account || "Connected Stripe account";
            }
            if (el.classList.contains("filter-categories")) { return L.filter_categories || "Product categories"; }
            if (el.classList.contains("filter-name")) { return L.filter_field || "Filter field"; }
            if (el.classList.contains("pwbe-filter-type") || el.classList.contains("filter-cat-type") || el.classList.contains("filter-product-type")) {
                return L.filter_match_type || "Match type";
            }
            if (el.classList.contains("pro-filter-input")) { return L.filter_search_text || "Search text"; }
            return "";
        };
        var stampAll = function (root) {
            var sels = (root || document).querySelectorAll(
                "select.bsd_spscwt_type, select.bsd_shipping_type, select.bsd_spscwt_shipping_type, select.sspscwsca_select, select.sspscwsca_prod_select, select.pwbe-filter-field, input.pro-filter-input"
            );
            sels.forEach(function (el) {
                // Skip if it already has an accessible name (aria-label, aria-labelledby,
                // a wrapping/associated <label>, or the select2-hidden mirror handling it).
                if (el.getAttribute("aria-label") || el.getAttribute("aria-labelledby")) return;
                if (el.id && document.querySelector('label[for="' + el.id + '"]')) return;
                var name = labelFor(el);
                if (name) el.setAttribute("aria-label", name);
            });
        };
        var readiness = (window.bsd_admin_plugin_vars && bsd_admin_plugin_vars.recipient_readiness) || {};
        var inactiveByMode = readiness.inactive || {};
        var inactiveText = readiness.inactive_text || "transfers inactive";
        var savedText = readiness.saved_text || "saved; transfers inactive";
        var inactiveSet = function (mode) {
            var ids = inactiveByMode[mode === "test" ? "test" : "live"] || [];
            return ids;
        };
        var applyRecipientReadiness = function (root) {
            var scope = root && root.querySelectorAll ? root : document;
            var selects = scope.querySelectorAll(
                "select.sspscwsca_select, select.sspscwsca_prod_select, select.spp_varlevel_account_select"
            );
            selects.forEach(function (select) {
                if (select.getAttribute("data-spp-readiness-managed") === "1") return;
                var mode = select.getAttribute("data-spp-recipient-mode")
                    || select.getAttribute("data-spp-active-mode")
                    || readiness.mode
                    || "live";
                var inactive = inactiveSet(mode);
                var explicitSaved = select.querySelector("option[selected]");
                var saved = select.getAttribute("data-spp-saved-recipient");
                if (saved === null) {
                    saved = explicitSaved ? explicitSaved.value : select.value;
                    select.setAttribute("data-spp-saved-recipient", saved || "");
                }
                Array.prototype.forEach.call(select.options, function (option) {
                    if (!option.value || inactive.indexOf(option.value) === -1) return;
                    if (!option.getAttribute("data-spp-base-label")) {
                        var baseLabel = option.textContent;
                        [" — " + savedText, " — " + inactiveText].forEach(function (suffix) {
                            if (baseLabel.slice(-suffix.length) === suffix) {
                                baseLabel = baseLabel.slice(0, -suffix.length);
                            }
                        });
                        option.setAttribute("data-spp-base-label", baseLabel);
                    }
                    var isSaved = saved !== "" && option.value === saved;
                    if (option.disabled !== !isSaved) {
                        option.disabled = !isSaved;
                    }
                    // Write the label only when it changes. Setting textContent replaces the
                    // option's text node, which the MutationObserver below sees as an added
                    // node and runs this again; an unconditional write looped forever and
                    // froze the Bulk Editor on stores with an inactive recipient (2026-11-25).
                    var label = option.getAttribute("data-spp-base-label")
                        + " — " + (isSaved ? savedText : inactiveText);
                    if (option.textContent !== label) {
                        option.textContent = label;
                    }
                });
                if (select.value && inactive.indexOf(select.value) !== -1 && select.value !== saved) {
                    select.value = "";
                }
            });
        };
        stampAll(document);
        applyRecipientReadiness(document);
        // main.js historically copied the first global row's options, including
        // its saved selection. Normalize the newly-added row after that handler
        // finishes so a saved inactive recipient never becomes a new choice.
        $(document).on("click.sppRecipientReadiness", ".add_new_account", function () {
            window.setTimeout(function () {
                var rows = document.querySelectorAll(".bsd_connect_acc_id_row");
                var row = rows.length ? rows[rows.length - 1] : null;
                var select = row ? row.querySelector("select.sspscwsca_select") : null;
                if (!select) return;
                select.value = "";
                Array.prototype.forEach.call(select.options, function (option) {
                    option.removeAttribute("selected");
                    if (option.getAttribute("data-readiness") === "inactive") {
                        option.disabled = true;
                        var savedSuffix = " — " + savedText;
                        if (option.textContent.slice(-savedSuffix.length) === savedSuffix) {
                            option.textContent = option.textContent.slice(0, -savedSuffix.length)
                                + " — " + inactiveText;
                        }
                    }
                });
                if ($(select).data("select2")) {
                    $(select).trigger("change.select2");
                }
            }, 0);
        });
        if (window.MutationObserver) {
            var mo = new MutationObserver(function (muts) {
                for (var i = 0; i < muts.length; i++) {
                    if (muts[i].addedNodes && muts[i].addedNodes.length) {
                        stampAll(document);
                        applyRecipientReadiness(document);
                        break;
                    }
                }
            });
            mo.observe(document.body, { childList: true, subtree: true });
        }
    })();

});

function fetch_bulk_editor_search_result(search_type = "search", paged = 1, query_snapshot = null) {

    var filter_types = [];
    var filter_contain = [];
    var filter_value = [];
    var error = 0;
    var all_variations = false;
    var storedQuery = sppBulkCloneQuery(query_snapshot);
    if (storedQuery) {
        search_type = storedQuery.search_type;
        filter_types = storedQuery.filter_type;
        filter_contain = storedQuery.filter_contain;
        filter_value = storedQuery.filter_value;
        all_variations = storedQuery.all_variations;
    } else {
        $("p.error").remove();
        if (search_type == "search") {
            $(".filter-name").each(function () {
                var data_id = $(this).attr("data-id");
                filter_types.push($(this).val());
                if ($(this).val() == 'categories') {
                    filter_contain.push($(".filter-cat-type[data-id=" + data_id + "]").val());
                    if ($.trim($(".filter-categories[data-id=" + data_id + "]").val()) == '') {
                        $(".filter-categories[data-id=" + data_id + "]").closest(".category-fields").append("<p class='error'>This field is required!</p>");
                        error = 1;
                    }
                    filter_value.push($(".filter-categories[data-id=" + data_id + "]").val());
                } else {
                    filter_contain.push($(".filter-product-type[data-id=" + data_id + "]").val());
                    if ($.trim($(".pro-filter-input[data-id=" + data_id + "]").val()) == '') {
                        $(".pro-filter-input[data-id=" + data_id + "]").closest(".product-fields").append("<p class='error'>This field is required!</p>");
                        error = 1;
                    }
                    filter_value.push($(".pro-filter-input[data-id=" + data_id + "]").val());
                }
            });
        }

        if ($("#all_variations").is(":checked")) {
            all_variations = true;
        }
    }

    var page = parseInt(paged, 10);
    if (!Number.isFinite(page) || page < 1) {
        page = 1;
    }
    var requestQuery = sppBulkCloneQuery({
        search_type: search_type,
        filter_type: filter_types,
        filter_contain: filter_contain,
        filter_value: filter_value,
        all_variations: all_variations,
        paged: page
    });
    if (error == 0) {
        return $.ajax({
            url: ajaxurl,
            type: 'post',
            dataType: 'json',
            beforeSend: function () {
                $(".filter-loader").css("display", "flex");
            },
            data: {
                action: 'fetch_search_result',
                filter_type: requestQuery.filter_type,
                all_variations: requestQuery.all_variations,
                filter_contain: requestQuery.filter_contain,
                filter_value: requestQuery.filter_value,
                paged: requestQuery.paged,
                search_type: requestQuery.search_type,
                security: bsd_admin_plugin_vars.security
            },
            success: function (response) {
                if (response && response.success === true && response.data && typeof response.data.data === "string") {
                    $(".filter-loader").hide();
                    $(".product-result").html(response.data.data);
                    sppBulkRenderedQuery = sppBulkCloneQuery(requestQuery);
                    bulk_editor_which_btn_clicked = requestQuery.search_type;
                    $(".result-coutn", document).html("");
                    $(".result-coutn", document).html(response.data.total_text);
                    set_select2();
                }
            }
        });
    }
    return null;
}

function bsdSppInitBulkFilterSelect2() {
    $('.pwbe-filter-select').each(function () {
        var $select = $(this);
        var labels = (window.bsd_admin_plugin_vars && bsd_admin_plugin_vars.a11y_labels) || {};
        var label = $select.attr('aria-label') || labels.filter_categories || 'Product categories';
        $select.select2();
        $select.next('.select2').find('.select2-search__field').attr('aria-label', label);
    });
}

function set_select2() {
    if ($(".sspscwsca_select").length) {
        $('.sspscwsca_select').select2({
            width: '100%',
            placeholder: "Select",
            allowClear: true,
            templateResult: formatOptions,
            matcher: function (params, data) {
                if ($.trim(params.term) === '') {
                    return data;
                }
                var term = params.term.toLowerCase();
                if ((data.text && data.text.toLowerCase().indexOf(term) > -1) ||
                    (data.id && data.id.toLowerCase().indexOf(term) > -1)) {
                    return data;
                }
                return null;
            },
            language: {
                noResults: function () {
                    // 3.8.0 — catch-at-failure: when a just-added Stripe account is
                    // missing from the list, offer a one-click "Sync from Stripe"
                    // (pulls live + test from Stripe, same as the table's Sync button)
                    // alongside the legacy add-by-typed-ID fallback. escapeMarkup is
                    // identity for this instance, so this markup renders as-is.
                    var lbls = (typeof bsd_admin_plugin_vars !== 'undefined' && bsd_admin_plugin_vars.sync_accounts_labels) ? bsd_admin_plugin_vars.sync_accounts_labels : {};
                    var cta  = lbls.cta || 'Sync from Stripe';
                    return 'No Result Found! <button type="button" class="no-results-sync-btn button button-secondary button-small">' + cta + '</button> <button type="button" class="no-results-btn">Click to add it</button>';
                },
            },
            escapeMarkup: function (markup) {
                return markup;
            },
            templateSelection: function (data) {
                // 3.8.1 — show compact Live/Test dots beside the chosen business.
                // Return an HTML *string* (not a jQuery node): the bundled Select2
                // 4.0.13 renders a node fine, but a foreign Select2/selectWoo build
                // (common on cloned/multi-plugin sites) stringifies a node to
                // "[object Object]" in the single-selection header. outerHTML keeps
                // the dots; createTextNode guarantees the Stripe-controlled name is
                // HTML-escaped in the serialized string. escapeMarkup is identity here.
                var el = data.element;
                if (data.id && el && (el.getAttribute('data-live') !== null || el.getAttribute('data-test') !== null)) {
                    return $('<span class="spp-selection"></span>')
                        .append(document.createTextNode(data.text))
                        .append(spp_account_lights(el.getAttribute('data-live') || '', el.getAttribute('data-test') || '', true))
                        .prop('outerHTML');
                }
                return data.text;
            }

        }).on('select2-open', function () {

            // however much room you determine you need to prevent jumping
            var requireHeight = 600;
            var viewportBottom = $(window).scrollTop() + $(window).height();

            // figure out if we need to make changes
            if (viewportBottom < requireHeight) {
                // determine how much padding we should add (via marginBottom)
                var marginBottom = requireHeight - viewportBottom;

                // adding padding so we can scroll down
                $(".aLwrElmntOrCntntWrppr").css("marginBottom", marginBottom + "px");

                // animate to just above the select2, now with plenty of room below
                $('html, body').animate({
                    scrollTop: $(".sspscwsca_select").offset().top - 10
                }, 1000);
            }
        });

        $(document).on("click", ".no-results-btn", function (e) {
            e.stopImmediatePropagation();
            var no_results_btn_obj = $(this);
            // select2-results__options
            var get_select2_id = $(no_results_btn_obj).parents(".select2-results__options").attr("id");
            get_select2_id = get_select2_id.replace("select2-", "");
            get_select2_id = get_select2_id.replace("-results", "");

            var entered_id = $('.select2-search__field')[0].value;
            var target_select = $(".select2.select2-container--open").prev(".sspscwsca_select");
            var data = {
                action: "add_custom_account",
                account_id: entered_id,
                security: bsd_admin_plugin_vars.security
            };
            var option_html = '<option value="' + entered_id + '">' + entered_id + '</option>';
            $(".sspscwsca_select").prepend(option_html);
            target_select.val(entered_id).change();
            $.ajax({
                url: bsd_admin_plugin_vars.ajax_url,
                type: "post",
                data: data,
                success: function (response) {
                    if (response && response.success) {
                        var label = spp_build_account_label({
                            account_id: entered_id,
                            account_name: response.account_name || '',
                            account_email: response.account_email || ''
                        });
                        $(".sspscwsca_select option[value='" + entered_id + "']").text(label);
                    }
                }
            });
        });

        // 3.8.0 — "Sync from Stripe" inside the dropdown's no-results state.
        // Pulls the latest connected accounts (live + test) via the same
        // mode-agnostic sync the accounts-table button uses, then reloads so the
        // freshly-synced accounts render in every account dropdown. Capture-phase
        // stopImmediatePropagation mirrors the add-by-ID handler so Select2 does
        // not swallow the click.
        $(document).on("click", ".no-results-sync-btn", function (e) {
            e.preventDefault();
            e.stopImmediatePropagation();
            var $btn = $(this);
            var lbls = (typeof bsd_admin_plugin_vars !== 'undefined' && bsd_admin_plugin_vars.sync_accounts_labels) ? bsd_admin_plugin_vars.sync_accounts_labels : {};
            if ($btn.prop('disabled')) { return; }
            $btn.prop('disabled', true).text(lbls.syncing || 'Syncing…');
            $.ajax({
                url: bsd_admin_plugin_vars.ajax_url,
                type: "post",
                data: {
                    action: "spp_sync_all_modes",
                    _wpnonce: bsd_admin_plugin_vars.sync_accounts_nonce
                },
                success: function (response) {
                    if (response && response.success) {
                        window.location.reload();
                    } else {
                        $btn.prop('disabled', false).text(lbls.failed || 'Sync failed — try again');
                    }
                },
                error: function () {
                    $btn.prop('disabled', false).text(lbls.failed || 'Sync failed — try again');
                }
            });
        });


    }
}



function spp_build_account_label(item) {
    var name  = (item.account_name != null && item.account_name !== '' && item.account_name !== item.account_id) ? item.account_name : '';
    var email = (item.account_email != null && item.account_email !== '') ? item.account_email : '';
    if (name && email) {
        return name + ' - ' + email;
    } else if (name) {
        return name;
    } else if (email) {
        return email;
    }
    return item.account_id;
}

/*
 * 3.8.0 — build a per-business "Live / Test lights" element from an option's
 * data-live / data-test attributes (each holds that mode's acct_ id, or '' when
 * the business isn't connected in that mode). Green dot = connected live, amber =
 * connected test, grey = not connected. Returns a jQuery NODE TREE (never an HTML
 * string) and uses createTextNode for the only dynamic text, so a Stripe-controlled
 * business name can never inject markup even though escapeMarkup is the identity
 * function for this Select2 instance. Per merchant feedback there is deliberately
 * NO "⚠ not in active mode" marker — mode warnings live in the admin notices, not
 * the dropdown.
 */
function spp_account_lights(live, test, compact) {
    var $wrap = $('<span></span>').addClass(compact ? 'spp-sel-lights' : 'spp-lights');
    var modes = [['live', 'Live', live], ['test', 'Test', test]];
    for (var i = 0; i < modes.length; i++) {
        var on     = !!(modes[i][2] && modes[i][2] !== '');
        var dotCls = on ? ('spp-dot-' + modes[i][0]) : 'spp-dot-off';
        var $dot   = $('<span></span>').addClass('spp-dot').addClass(dotCls)
            .attr('title', modes[i][1] + (on ? ' connected' : ' not connected'));
        if (compact) {
            $wrap.append($dot);
        } else {
            $wrap.append(
                $('<span class="spp-light"></span>')
                    .append($dot)
                    .append(document.createTextNode(' ' + modes[i][1]))
            );
        }
    }
    return $wrap;
}

function formatOptions(repo) {
    var el        = repo.element;
    var hasLights = !!(el && (el.getAttribute('data-live') !== null || el.getAttribute('data-test') !== null));

    var $container = $(
        "<div class='select2-result-repository clearfix'>" +
        "<div class='select2-result-repository__meta'>" +
        "<div class='select2-result-repository__title'></div>" +
        "<div class='select2-result-repository__description'></div>" +
        "</div>" +
        "</div>"
    );

    $container.find(".select2-result-repository__title").text(repo.text);

    var $desc = $container.find(".select2-result-repository__description");
    if (repo.id && hasLights) {
        // per-business row → render the Live/Test lights instead of a single id.
        $desc.append(spp_account_lights(el.getAttribute('data-live') || '', el.getAttribute('data-test') || '', false));
    } else {
        // "Select" placeholder or a legacy/unrecognised id → keep the id text.
        $desc.text(repo.id || '');
    }

    return $container;
}

function fetch_account_ajax() {
    var data = {
        action: "fetch_accounts",
        page: window.current_page,
        security: bsd_admin_plugin_vars.security
    };
    $.ajax({
        url: bsd_admin_plugin_vars.ajax_url,
        type: "post",
        data: data,
        success: function (response) {
            if (!response.is_finished) {
                window.current_page = response.current_page;
                if (response.new_account_ids.length > 0) {
                    var option_html = "";
                    response.new_account_ids.forEach(function (item, index) {
                        option_html += '<option value="' + item.account_id + '">' + spp_build_account_label(item) + '</option>';
                    });
                    $(".sspscwsca_select").append(option_html);
                }
                fetch_account_ajax();
            } else {
                if ("new_account_ids" in response && response.new_account_ids.length > 0) {
                    var option_html = "";
                    response.new_account_ids.forEach(function (item, index) {
                        option_html += '<option value="' + item.account_id + '">' + spp_build_account_label(item) + '</option>';
                    });
                    $(".sspscwsca_select").append(option_html);


                }
                $("#sync_btn_text").show();
                $("#sync_accounts_btn .bsd_loader").hide();
                $("#sync_accounts_btn").removeClass("disabled");
                alert(response.message);
            }

        }
    });
}

function clear_accounts_ajax() {
    var data = {
        action: "clear_accounts",
        page: window.current_page,
        security: bsd_admin_plugin_vars.security
    };
    $.ajax({
        url: bsd_admin_plugin_vars.ajax_url,
        type: "post",
        data: data,
        success: function (response) {
            $("#csync_btn_text").show();
            $("#csync_accounts_btn .bsd_loader").hide();
            $("#csync_accounts_btn").removeClass("disabled");

            window.location.reload(true);

        }
    });
}
