document.addEventListener('DOMContentLoaded', function() {

	bsd_scsp_ConnectedAccountID = document.getElementById('bsd_split_pay_stripe_connect_woo_stripe_connected_account');

// TO DO: Refactor to use function outside DOMContentLoaded
	if ( bsd_scsp_ConnectedAccountID ) {
		bsd_scsp_ConnectedAccountID.addEventListener('click', function() {

		  if (bsd_scsp_ConnectedAccountID.type === 'password') {
		    bsd_scsp_ConnectedAccountID.type = 'text';
		  } else {
		    bsd_scsp_ConnectedAccountID.type = 'password';
		  }			

		});
	}

}, false);

const bsdWCSCSPshowProtectedField = (ele) => {
	console.log('Entered function')
  if (ele.type === 'password') {
  	console.log('type is password so set to text')
    ele.type = 'text';
  } else {
    ele.type = 'password';
    console.log(ele)
    console.log('type is text so set to password')
  }
}