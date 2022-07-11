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

  bsdSCSPDefaultPctHelper();

}, false);

const bsdWCSCSPshowProtectedField = (ele) => {
  if (ele.type === 'password') {
  	console.log('type is password so set to text')
    ele.type = 'text';
  } else {
    ele.type = 'password';
    console.log(ele)
    console.log('type is text so set to password')
  }
}

const bsdSCSPDefaultPctHelper = () => {
  bsdDefaultPercentage = document.getElementById('bsd_split_pay_stripe_connect_woo_transfer_percentage');

  if (bsdDefaultPercentage) {
    let ele = document.createElement('p');
    ele.className = 'bsd-scsp-helper-text';

    ele.innerHTML = 'Used if a product-level transfer percentage is not set.';
    bsdDefaultPercentage.parentNode.insertBefore(ele, bsdDefaultPercentage.nextSibling);    
  }
}