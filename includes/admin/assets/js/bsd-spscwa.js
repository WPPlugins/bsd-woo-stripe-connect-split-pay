var $ = jQuery;
$(document).ready(function () {
    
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