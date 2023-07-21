var $ = jQuery;
$(document).ready(function () {
    /* var sync_accounts_btn_html = $("#sync_accounts_btn").clone();
    $("#sync_accounts_btn").remove();
    $(".bsd-scsp-settings .form-table tr:first-child th").html(sync_accounts_btn_html);
    $("#sync_accounts_btn").show();

    var csync_accounts_btn_html = $("#csync_accounts_btn").clone();
    $("#csync_accounts_btn").remove();
    $(".bsd-scsp-settings .form-table tr:first-child th").append(csync_accounts_btn_html);
    $("#csync_accounts_btn").show(); */
    set_select2();
    
    
    
    window.current_page = 2;
    $("#sync_accounts_btn").on("click", function () {
        fetch_account_ajax();
        $("#sync_btn_text").hide();
        $("#sync_accounts_btn .bsd_loader").show();
        $("#sync_accounts_btn").addClass("disabled");

    });

    $("#csync_accounts_btn").on("click", function () {
        clear_accounts_ajax();
        $("#csync_btn_text").hide();
        $("#csync_accounts_btn .bsd_loader").show();
        $("#csync_accounts_btn").addClass("disabled");
        
    });

    /* $(document).on("click", ".copy_account_id", function() {
        var select_id = $(this).attr("data-select_id");
        var copyText = $('#' + select_id).select2('data')[0].id;
        
        if(copyText != ""){
            var value= `<input value="${copyText}" id="selVal" />`;
            $('body').append(value);
            $("#selVal").select();
            document.execCommand("Copy");
            $('body').find("#selVal").remove();
        }
    }); */

    /* $(document).on("change", ".bsd_spscwt_type", function(){
        var selected_type = $(this).val();
        if(selected_type == "amount"){
            $(this).siblings(".bsd_spscwtp_input").hide();
            $(this).siblings(".bsd_spscwt_amount").show();
            
        }else {
            $(this).siblings(".bsd_spscwt_amount").hide();
            $(this).siblings(".bsd_spscwtp_input").show();
        }
    }); */

    $("#_bsd_spscwt_product_type").on("change", function(){
        var selected_type = $(this).val();
        if(selected_type == "amount"){
            $(".bsd_scsptp").hide();
            $(".bsd_spscwt_product_amount").show();
            
        }else {
            $(".bsd_spscwt_product_amount").hide();
            $(".bsd_scsptp").show();
        }
    });

    $(document).on("change", "._bsd_spscwt_product_type", function(){
        var selected_type = $(this).val();
        if(selected_type == "amount"){
            $(this).parent().siblings(".bsd_scsptp").hide();
            $(this).parent().siblings(".bsd_spscwt_product_amount").show();
            
        }else {
            $(this).parent().siblings(".bsd_spscwt_product_amount").hide();
            $(this).parent().siblings(".bsd_scsptp").show();
        }
    });
    // let crow_index = parseInt($(".bsd_connect_acc_id_row").length);
    // $(document).on("click", ".add_new_account", function(){
        
    //     var last_index = (crow_index - 1);
    //     crow_index++;
    //     var select_html = $("#sspscwsca_select_0").html();

    //     var row_html = '<tr class="bsd_connect_acc_id_row" data-crow_index="'+crow_index+'">'+
        
    //     '	<td>'+
    //     '		<div class="bsd_stripe_select_wrapper">'+
    //     '			<select name="bsd_split_pay_stripe_connect_woo_stripe_connected_account['+crow_index+']" id="sspscwsca_select_'+crow_index+'" class="sspscwsca_select">'+select_html+
    //     '			</select>';
    //     row_html += '</td>';
    //     row_html += '<td>';
    //     row_html += '<select name="bsd_spscwt_type['+crow_index+']" class="bsd_spscwt_type" id="bsd_spscwt_type_'+crow_index+'">'+
    //     '   <option value="percentage">Percentage</option>';
    //     if(bsd_admin_plugin_vars.can_use_premium_code){
    //         row_html += '   <option value="amount">Fixed Amount</option>';
    //     }else{
    //         row_html += '   <option value="amount" disabled="true">Fixed Amount</option>';
    //     }
        
    //     row_html += '</select>';
        
    //     if(bsd_admin_plugin_vars.can_use_premium_code){
    //         row_html += '<input type="number" min="0" max="100" step=".01" id="bsd_split_pay_stripe_connect_woo_transfer_percentage_'+crow_index+'" name="bsd_split_pay_stripe_connect_woo_transfer_percentage['+crow_index+']" value="" placeholder="e.g. 10" class="bsd_spscwtp_input">'+
    //         '<input type="number" min="0" step=".01" id="bsd_spscwt_amount_" name="bsd_spscwt_amount['+crow_index+']" value="" placeholder="e.g. 20" class="bsd_spscwt_amount bsd_hidden">';
    //     }else{
    //         row_html += "<input type=number' min='0' max='100' step='1' id='bsd_split_pay_stripe_connect_woo_transfer_percentage_"+crow_index+"' name='bsd_split_pay_stripe_connect_woo_transfer_percentage["+crow_index+"]' value='' placeholder='e.g. 10' class='bsd_spscwtp_input'   />";
    //     }
        
    //     row_html += '<input type="hidden" name="bsd_connected_acc_primary_id['+crow_index+']"  value="0">';
    //     row_html += '<p class="bsd-scsp-helper-text">Used if a product-level transfer value is not set.</p>';
    //     row_html += '</td>';

    //     row_html += '<td>';

    //     row_html += ''+
    //     '<button class="copy_account_id" data-select_id="sspscwsca_select_'+crow_index+'" type="button">'+
    //                 '   <img src="'+bsd_admin_plugin_vars.bsd_scsp_plugin_uri+'assets/copy-account-id.svg" alt="copy-account-id" title="Copy Account ID" />'+
    //                 '   </button>'+
    //     /* '			<button class="add_new_account" data-select_row_id="'+crow_index+'" type="button">Add new account</button>'+ */
    //     '			<button class="remove_account" data-select_row_id="'+crow_index+'" type="button">'+
    //     '               <img src="'+bsd_admin_plugin_vars.bsd_scsp_plugin_uri+'assets/remove-account-id.png" alt="remove-account-id" title="Remove account" />'+   
    //     '           </button>'+
    //     '		</div>'+
    //     '	</td>'+
    //     '</tr>';
	
    //     $("tr[data-crow_index]:last").after(row_html);
        
    //     $(".sspscwsca_select").each(function(index, ele){
    //         if($(ele).data('select2')){
    //             $(ele).select2("destroy");
                
    //         }else{
    //             $(ele).val('');
    //         }
    //     }); 
        
    //     set_select2();
        
    // });
    /* let remove_row_id = null;
    let removed_db_id = null;
    let all_removed_ids = null;
    let remove_id_string = null;
    $(document).on("click", ".remove_account", function(){
        remove_row_id = $(this).attr("data-select_row_id");
        removed_db_id = $(this).siblings(".bsd_connected_acc_primary_id").val();
        all_removed_ids = $("#bsd_connected_acc_primary_remove_ids").val();
        if(remove_row_id != null){
            $("tr[data-crow_index='"+remove_row_id+"']").remove();
            if(typeof removed_db_id !== "undefined"){
                if($.trim(all_removed_ids) == ""){
                    remove_id_string = removed_db_id;
                }else{
                    remove_id_string = all_removed_ids+", "+removed_db_id;
                }
                $("#bsd_connected_acc_primary_remove_ids").val(remove_id_string);
            }
            
            crow_index--;
        }
    }); */

});

function set_select2(){
    if ($(".sspscwsca_select").length) {
        $('.sspscwsca_select').select2({
            width: 'element',
            placeholder: "Select",
            allowClear: true,
            templateResult: formatOptions,
            language: {
                noResults: function () {
                    return 'No Result Found! <button class="no-results-btn">Click to add it</button>';
                },
            },
            escapeMarkup: function (markup) {
                return markup;
            },
            // closeOnSelect: false,
            templateSelection: function(data) {
                if(data.id !== ""){
                    return data.text + " - "+ data.id;
                }
                return data.text;
            }

        }).on('select2-open', function() {

            // however much room you determine you need to prevent jumping
            var requireHeight = 600;
            var viewportBottom = $(window).scrollTop() + $(window).height();
    
            // figure out if we need to make changes
            if (viewportBottom < requireHeight) 
            {           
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
        
        $(document).on("click", ".no-results-btn", function(e){
            e.stopImmediatePropagation();
            var no_results_btn_obj = $(this);
            // select2-results__options
            var get_select2_id = $(no_results_btn_obj).parents(".select2-results__options").attr("id");
            get_select2_id = get_select2_id.replace("select2-", "");
            get_select2_id = get_select2_id.replace("-results", "");
            console.log(get_select2_id);
            var data = {
                action: "add_custom_account",
                account_id: $('.select2-search__field')[0].value
            };
            $.ajax({
                url: bsd_admin_plugin_vars.ajax_url,
                type: "post",
                data: data,
                success: function (response) {}
            });
            var option_html = '<option value="' + $('.select2-search__field')[0].value + '">' + $('.select2-search__field')[0].value + '</option>';
            $(".sspscwsca_select").prepend(option_html);
            $(".select2.select2-container--open").prev(".sspscwsca_select").val($('.select2-search__field')[0].value).change();
        });
        

    }
}

function formatOptions(repo) {


    var $container = $(
        "<div class='select2-result-repository clearfix'>" +
        "<div class='select2-result-repository__meta'>" +
        "<div class='select2-result-repository__title'></div>" +
        "<div class='select2-result-repository__description'></div>" +
        "</div>" +
        "</div>"
    );

    $container.find(".select2-result-repository__title").text(repo.text);
    $container.find(".select2-result-repository__description").text(repo.id);

    return $container;
}

function fetch_account_ajax() {
    var data = {
        action: "fetch_accounts",
        page: window.current_page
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
                    var account_name = "";
                    response.new_account_ids.forEach(function (item, index) {
                        if (item.account_name != null) {
                            account_name = item.account_name;
                        } else {
                            account_name = item.account_id;
                        }
                        option_html += '<option value="' + item.account_id + '">' + account_name + '</option>';
                    });
                    $(".sspscwsca_select").append(option_html);
                }
                fetch_account_ajax();
            } else {
                if ("new_account_ids" in response && response.new_account_ids.length > 0) {
                    var option_html = "";
                    var account_name = "";
         
                        response.new_account_ids.forEach(function (item, index) {
                            if (item.account_name != null) {
                                account_name = item.account_name;
                            } else {
                                account_name = item.account_id;
                            }
                            option_html += '<option value="' + item.account_id + '">' + account_name + '</option>';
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

function clear_accounts_ajax(){
    var data = {
        action: "clear_accounts",
        page: window.current_page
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