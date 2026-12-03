$(function(){
function esc(x){return String(x==null?'':x).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}
function csrf(){return {'X-Trade-CSRF':$('meta[name=trade-csrf]').attr('content')};}
function money(x){return '£'+Number(x||0).toFixed(2);}
function err(x){if(window.toastr)toastr.error(x);else alert(x);}
function controls(r){if(r.PriceStatus&&r.PriceStatus!=='current')return '<span>'+esc(r.Quantity)+'</span>';return '<div class="basket-qty" data-line="'+esc(r.LineId)+'"><button class="qty-minus" type="button" aria-label="Decrease quantity">−</button><span>'+esc(r.Quantity)+'</span><button class="qty-plus" type="button" aria-label="Increase quantity">+</button></div>';}
function remove(r){return '<button type="button" class="btn btn-outline-danger btn-sm remove-line" data-line="'+esc(r.LineId)+'">Remove</button>';}
var clearToken="",busy=false;
function load(){
$("#resultsDiv button").prop("disabled",true);
$.ajax({url:'functions/baskettable.php',method:'POST',dataType:'json'}).done(function(rows){
if(!Array.isArray(rows)){$('#resultsDiv').text('Could not verify your basket. Please contact LTC or reload the page.');return;}
clearToken=rows.length?rows[0].ClearToken:"";
var count=rows.reduce(function(n,r){return n+Number(r.Quantity);},0);$(".ltc-count").text(count).closest("a").attr("aria-label","Basket, "+count+" tyres");
var stale=rows.some(function(r){return r.PriceStatus!=='current';});
var sub=0,desktop='<div class="basket-desktop table-responsive"><table class="table table-striped align-middle"><thead><tr><th>Manufacturer</th><th>Description</th><th>Unit price (exc VAT)</th><th>Qty</th><th>Line total</th><th></th></tr></thead><tbody>',mobile='<div class="basket-mobile">';
rows.forEach(function(r){var price=Number(r.UnitSellPrice),qty=Number(r.Quantity);sub+=Math.round(price*100)*qty;
var warning=r.PriceStatus==='price_changed'?'<div class="small text-danger">Current price: '+money(r.CurrentUnitSellPrice)+' — remove and search again.</div>':r.PriceStatus==='unavailable'?'<div class="small text-danger">Availability changed — remove and search again.</div>':'';
var delivery='<div class="small mt-1">Estimated delivery: '+esc(r.DeliveryLabel||'Unavailable')+'</div>'+(r.DeliveryChanged?'<div class="small text-warning">Delivery date changed since selection. Review before ordering.</div>':'');
desktop+='<tr><td class="fw-bold">'+esc(r.Manufacturer)+'</td><td>'+esc(r.TyreDesc)+delivery+warning+'</td><td>'+money(price)+'</td><td>'+controls(r)+'</td><td>'+money(price*qty)+'</td><td>'+remove(r)+'</td></tr>';
mobile+='<article class="basket-card"><strong>'+esc(r.Manufacturer)+'</strong><div class="mb-3">'+esc(r.TyreDesc)+delivery+warning+'</div><div class="d-flex justify-content-between align-items-center gap-2 flex-wrap"><div><small class="text-muted">Unit price (exc VAT)</small><div class="basket-price">'+money(price)+'</div></div>'+controls(r)+'</div><div class="d-flex justify-content-between mt-3"><span>Line total</span><strong>'+money(price*qty)+'</strong></div><div class="mt-3">'+remove(r)+'</div></article>';
});
desktop+='</tbody></table></div>';mobile+='</div>';
var totals='<div class="basket-summary border-top pt-3"><div class="d-flex justify-content-between"><span>Subtotal (exc VAT)</span><strong>'+money(sub/100)+'</strong></div><div class="d-flex justify-content-between"><span>VAT (20%)</span><strong>'+money(Math.round(sub/5)/100)+'</strong></div><div class="d-flex justify-content-between fs-5 mt-2"><strong>Total (inc VAT)</strong><strong>'+money((sub+Math.round(sub/5))/100)+'</strong></div></div>';
var actions='<div class="d-flex justify-content-between flex-wrap gap-2 mt-4"><a href="smart-search.php" class="btn btn-outline-primary">Continue shopping</a><button class="btn btn-outline-danger deleteall">Delete basket</button><button class="btn btn-primary checkout" '+(stale?'disabled':'')+'>Proceed to checkout</button></div>';
$('#resultsDiv').html(rows.length?(stale?'<div class="alert alert-warning">Prices or availability have changed. Remove affected items and search again before checkout. Basket totals below are your previous quoted prices.</div>':'')+desktop+mobile+totals+actions:'<div class="alert alert-info">Your basket is empty.</div><a class="btn btn-primary" href="smart-search.php">Smart Search</a>');
}).fail(function(xhr){var message=xhr.responseJSON&&xhr.responseJSON.error||'Could not verify your basket. Reload this page before ordering.';$('#resultsDiv').empty().append($('<div class="alert alert-warning">').text(message));err('Could not load basket.');});
}
$(document).on('click','.qty-plus,.qty-minus',function(){if(busy)return;var c=$(this).closest('.basket-qty'),q=Number(c.find('span').text())+($(this).hasClass('qty-plus')?1:-1);if(q<1||q>99){err('Quantity must be between 1 and 99.');return;}$.ajax({url:'functions/basketfunctions.php',method:'POST',headers:csrf(),data:{operation:'Edit',line_id:c.attr('data-line'),quantity:q}}).done(function(t){if(String(t).startsWith('Error:'))err(t);else load();}).fail(function(x){err(x.responseText||'Unable to update quantity.');});});
$(document).on('click','.remove-line',function(){if(busy||!confirm('Remove this tyre offer?'))return;$.ajax({url:'functions/basketdeletesingle.php',method:'POST',headers:csrf(),data:{line_id:$(this).attr('data-line')}}).done(function(t){if(String(t).startsWith('Error:'))err(t);else load();}).fail(function(x){err(x.responseText||'Unable to remove tyre.');});});
$(document).on('click','.deleteall',function(){if(!busy&&confirm('Delete the entire basket?'))$.ajax({url:'functions/basketdeleteall.php',method:'POST',headers:csrf(),data:{clear_token:clearToken}}).done(load).fail(function(){err('Unable to clear basket.');});});
$(document).on('click','.checkout',function(){location.href='checkout.php';});
$(document).ajaxSend(function(e,x,s){if(/basket(functions|deletesingle|deleteall)\.php/.test(s.url)){busy=true;$('#resultsDiv button').prop('disabled',true);}});
$(document).ajaxComplete(function(e,x,s){if(/basket(functions|deletesingle|deleteall)\.php/.test(s.url)){busy=false;if(x.status>=400)load();}});
load();
});
