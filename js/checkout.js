$(function () {
  function esc(v){return String(v==null?'':v).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}
  function csrf(){return {'X-Trade-CSRF':$('meta[name=trade-csrf]').attr('content')};}
function money(v){return '£'+Number(v||0).toFixed(2);}
  var termsUrl=$('meta[name=trade-terms-url]').attr('content')||'';
  var termsToken=$('meta[name=trade-terms-token]').attr('content')||'';
  var termsReady=!!(termsUrl&&termsToken);
  function noteLength(value){return Array.from(String(value).replace(/\r\n?/g,'\n')).length;}
  function updateNotes(input){
    var length=noteLength(input.value);
    input.setCustomValidity(length>250?'Delivery notes must be 250 characters or fewer.':'');
    $('#notes-count').text(length+' / 250 characters').toggleClass('text-danger',length>250);
    return length<=250;
  }
  function error(msg){if(window.toastr)toastr.error(msg);else alert(msg);}
  $.when(
    $.ajax({url:'functions/userfetchsingle.php',method:'POST',dataType:'json'}),
    $.ajax({url:'functions/baskettable.php',method:'POST',dataType:'json'})
  ).done(function(userResult,basketResult){
    var user=userResult[0]||{}, rows=basketResult[0]||[];
    if(!Array.isArray(rows)){error('Unable to load basket details.');return;}
    if(rows.some(function(r){return r.PriceStatus!=='current';})){$('#resultsDiv').html('<div class="alert alert-warning">Your basket prices or availability have changed. Return to your basket, remove affected lines and search again.</div><a class="btn btn-outline-primary" href="basket.php">Back to basket</a>');return;}
    var review=rows.length?rows[0].CheckoutToken:'';
    if(rows.length&&!review){error('Delivery review unavailable. Reload checkout.');return;}
    var subtotal=0;
    var html='<div class="row g-3 align-items-stretch"><div class="col-12 col-lg-6"><section class="checkout-summary"><h4 class="mb-3">Order summary</h4>';
    rows.forEach(function(r){
      var price=Number(r.UnitSellPrice), qty=Number(r.Quantity);
      subtotal+=Math.round(price*100)*qty;
      html+='<div class="checkout-item"><div class="fw-bold">'+esc(r.Manufacturer||'Tyre')+'</div><div>'+esc(r.TyreDesc)+'</div><div class="small mt-1">Estimated delivery: '+esc(r.DeliveryLabel||'Unavailable')+'</div>'+(r.DeliveryChanged?'<div class="small text-warning">Delivery date changed since selection.</div>':'')+'<div class="d-flex justify-content-between gap-2 mt-2"><span>'+qty+' × '+money(price)+' ex VAT</span><strong class="checkout-price">'+money(qty*price)+'</strong></div></div>';
    });
    if(!rows.length) html+='<p class="text-muted">Your basket is empty.</p>';
    html+='<div class="checkout-totals"><div class="d-flex justify-content-between"><span>Subtotal (ex VAT)</span><strong>'+money(subtotal/100)+'</strong></div><div class="d-flex justify-content-between"><span>VAT (20%)</span><strong>'+money(Math.round(subtotal/5)/100)+'</strong></div><div class="d-flex justify-content-between total-pay mt-2"><strong>Total (inc VAT)</strong><strong>'+money((subtotal+Math.round(subtotal/5))/100)+'</strong></div></div><a class="btn btn-outline-primary mt-3" href="basket.php">← Back to basket</a></section></div>';
    html+='<div class="col-12 col-lg-6"><section class="checkout-details"><h4 class="mb-3">Order details</h4><form id="checkout_form" method="post"><input type="hidden" name="checkout_token" value="'+esc(review)+'">';
    html+='<div class="mb-3"><label for="order_name" class="form-label">Name</label><input class="form-control" id="order_name" name="order_name" autocomplete="name" required maxlength="150" placeholder="Enter your name"></div>';
    html+='<div class="mb-3"><label for="order_ref" class="form-label">Your reference / PO number</label><input class="form-control" id="order_ref" name="order_ref" required maxlength="150" placeholder="e.g. vehicle registration or PO"></div>';
    html+='<div class="mb-3"><label for="email" class="form-label">Email</label><input type="email" class="form-control" id="email" name="email" readonly autocomplete="email" value="'+esc(user.email)+'"></div>';
    html+='<div class="mb-3"><label for="notes" class="form-label">Delivery notes / special instructions (optional)</label><textarea id="notes" name="notes" class="form-control" rows="3" aria-describedby="notes-count"></textarea><small id="notes-count" class="text-muted" role="status" aria-live="polite">0 / 250 characters</small></div>';
    html+='<div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="delivery_agree" name="delivery_agree" value="1" required><label class="form-check-label" for="delivery_agree">I have reviewed the estimated delivery dates shown above.</label></div>';
    if(termsReady){
      html+='<input type="hidden" name="terms_token" value="'+esc(termsToken)+'"><div class="form-check mb-4"><input class="form-check-input" type="checkbox" id="agree" name="agree" required><label class="form-check-label" for="agree">I agree to the </label><a href="'+esc(termsUrl)+'" target="_blank" rel="noopener noreferrer">Terms &amp; Conditions of Sale</a> <small class="text-muted">(opens in a new tab)</small></div>';
    }else{
      html+='<div class="alert alert-warning" role="alert">Trade Terms &amp; Conditions of Sale are not currently available. Please contact LTC before placing an order. Your basket will be retained.</div>';
    }
    html+='<button class="btn btn-primary checkout-submit" id="submitbtn" type="submit" '+(!rows.length||!termsReady?'disabled':'')+'>Submit Order</button><p id="checkout-status" class="small mt-2" role="status" aria-live="polite"></p></form></section></div></div>';
    $('#resultsDiv').html(html);
  }).fail(function(){$('#resultsDiv').html('<div class="alert alert-warning">Could not load checkout. Return to your basket and review it before ordering.</div><a class="btn btn-outline-primary" href="basket.php">Back to basket</a>');error('Could not load checkout.');});
  $(document).on('input','#notes',function(){updateNotes(this);});
  $(document).on('submit','#checkout_form',function(e){
    e.preventDefault();
    var form=this;
    if(!termsReady){error('Trade Terms of Sale are not available. Please contact LTC.');return;}
    if(!updateNotes(form.elements.notes)||!form.checkValidity()){form.reportValidity();return;}
    var $btn=$('#submitbtn');
    if($btn.prop('disabled'))return;
    $btn.prop('disabled',true).text('Submitting…');
    $('#checkout-status').text('Please wait while your order is submitted.');
    $.ajax({url:'functions/basketcheckout.php',method:'POST',headers:csrf(),data:$(form).serialize(),dataType:'json'})
      .done(function(response){
        if(response && Number.isInteger(response.order_id) && response.order_id>0){
          window.location.href='order-confirmation.php?id='+encodeURIComponent(response.order_id);
        }else{
          error('Order was not confirmed. Check order history.');
          $('#checkout-status').text('Order not confirmed. Please check before retrying.');
          $btn.prop('disabled',false).text('Submit Order');
        }
      }).fail(function(xhr){
        error(xhr.responseText||'Unable to confirm order. Check order history before trying again.');
        $('#checkout-status').text(xhr.status===409?'Order not placed. Reload checkout and review the current details.':'Submission status uncertain. You may retry this same form safely, or check order history.');
        $btn.prop('disabled',false).text('Submit Order');
      });
  });
});
