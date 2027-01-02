document.addEventListener('DOMContentLoaded',function(){
 const open=m=>{if(m){m.classList.add('show');m.setAttribute('aria-hidden','false')}};
 const close=m=>{if(m){m.classList.remove('show');m.setAttribute('aria-hidden','true')}};
 document.querySelectorAll('[data-open-modal]').forEach(b=>b.addEventListener('click',()=>open(document.getElementById(b.dataset.openModal))));
 document.querySelectorAll('[data-close-modal]').forEach(b=>b.addEventListener('click',()=>close(b.closest('.modal'))));
 document.querySelectorAll('.modal').forEach(m=>m.addEventListener('click',e=>{if(e.target===m)close(m)}));
 document.addEventListener('keydown',e=>{if(e.key==='Escape')document.querySelectorAll('.modal.show').forEach(close)});
 const expenseListFilterForm=document.getElementById('expenseListFilterForm');
 const expenseListDateFilter=document.getElementById('expenseListDateFilter');
 const expenseListSearch=document.getElementById('expenseListSearch');
 const expenseListSpecificDate=document.getElementById('date');
 const expenseListDateFrom=document.getElementById('expenseDateFrom');
 const expenseListDateTo=document.getElementById('expenseDateTo');
 const expenseListDateSpecificField=expenseListSpecificDate?.closest('.filter-field');
 const expenseListDateRangeFields=[expenseListDateFrom?.closest('.filter-field'),expenseListDateTo?.closest('.filter-field')].filter(Boolean);
 const expenseListDateFilterError=document.querySelector('.expense-date-filter-error');
 let expenseListRequestSequence=0;
 let expenseListSearchTimer=0;
 async function refreshExpenseList(){
  if(!expenseListFilterForm)return;
  const requestId=++expenseListRequestSequence;
  const url=new URL(expenseListFilterForm.action,window.location.href);
  new FormData(expenseListFilterForm).forEach((value,key)=>url.searchParams.set(key,String(value)));
  url.searchParams.set('page','1');
  const perPage=document.querySelector('.expenses-table-panel .pagination-size-form select');
  if(perPage)url.searchParams.set('per_page',perPage.value);
  const currentBody=document.querySelector('.expenses-register-table tbody');
  const currentPagination=document.querySelector('.expenses-table-panel [data-pagination-bar]');
  const panel=document.querySelector('.expenses-table-panel');
  if(panel)panel.setAttribute('aria-busy','true');
  try{
   const response=await fetch(url,{credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}});
   if(!response.ok)throw new Error('Expense list refresh failed.');
   const html=await response.text();
   if(requestId!==expenseListRequestSequence)return;
   const nextDocument=new DOMParser().parseFromString(html,'text/html');
   const nextBody=nextDocument.querySelector('.expenses-register-table tbody');
   const nextPagination=nextDocument.querySelector('.expenses-table-panel [data-pagination-bar]');
   if(!currentBody||!nextBody||!currentPagination||!nextPagination)throw new Error('Expense list markup was unavailable.');
   currentBody.replaceWith(nextBody);
   currentPagination.replaceWith(nextPagination);
   const nextDateFilterError=nextDocument.querySelector('.expense-date-filter-error');
   if(expenseListDateFilterError&&nextDateFilterError){
    expenseListDateFilterError.textContent=nextDateFilterError.textContent;
    expenseListDateFilterError.hidden=nextDateFilterError.hidden;
   }
   window.history.replaceState({},'',url);
  }catch(error){
   if(requestId===expenseListRequestSequence)window.location.assign(url);
  }finally{
   if(requestId===expenseListRequestSequence&&panel)panel.removeAttribute('aria-busy');
  }
 }
 expenseListFilterForm?.addEventListener('submit',function(event){
  event.preventDefault();
  window.clearTimeout(expenseListSearchTimer);
  refreshExpenseList();
 });
 expenseListSearch?.addEventListener('input',function(){
  window.clearTimeout(expenseListSearchTimer);
  expenseListSearchTimer=window.setTimeout(refreshExpenseList,250);
 });
 expenseListDateFilter?.addEventListener('change',function(){
  if(!expenseListFilterForm)return;
  const isSpecific=this.value==='specific';
  const isRange=this.value==='range';
  if(!isSpecific&&expenseListSpecificDate)expenseListSpecificDate.value='';
  if(!isRange){if(expenseListDateFrom)expenseListDateFrom.value='';if(expenseListDateTo)expenseListDateTo.value='';}
  if(expenseListDateSpecificField)expenseListDateSpecificField.hidden=!isSpecific;
  expenseListDateRangeFields.forEach(field=>field.hidden=!isRange);
  if(isSpecific&&!expenseListSpecificDate?.value)return;
  refreshExpenseList();
 });
 expenseListSpecificDate?.addEventListener('change',function(){
  if(!expenseListFilterForm)return;
  if(this.value&&expenseListDateFilter)expenseListDateFilter.value='specific';
  if(!this.value&&expenseListDateFilter?.value==='specific')expenseListDateFilter.value='monthly';
  if(expenseListDateFrom)expenseListDateFrom.value='';
  if(expenseListDateTo)expenseListDateTo.value='';
  if(expenseListDateSpecificField)expenseListDateSpecificField.hidden=expenseListDateFilter?.value!=='specific';
  expenseListDateRangeFields.forEach(field=>field.hidden=true);
  refreshExpenseList();
 });
 [expenseListDateFrom,expenseListDateTo].forEach(input=>input?.addEventListener('change',function(){
  if(!expenseListFilterForm)return;
  if(expenseListDateFilter)expenseListDateFilter.value='range';
  if(expenseListSpecificDate)expenseListSpecificDate.value='';
  if(expenseListDateSpecificField)expenseListDateSpecificField.hidden=true;
  expenseListDateRangeFields.forEach(field=>field.hidden=false);
  refreshExpenseList();
 }));
 const classSelect=document.getElementById('expenseClassification'), category=document.getElementById('expenseCategory');
 const expenseForm=document.getElementById('recordExpenseForm');
 const expenseDate=document.getElementById('expenseDate');
 const expenseDateText=document.getElementById('expenseDateText');
 const voucherDateLabel=document.getElementById('voucherDateLabel');
 const voucherDate=document.getElementById('voucherDate');
 const voucherDateText=document.getElementById('voucherDateText');
 const paymentMethod=document.getElementById('paymentMethod');
 const referenceNumberLabel=document.getElementById('referenceNumberLabel');
 const referenceNumber=document.getElementById('referenceNumber');
 const referenceNumberDisplay=document.getElementById('referenceNumberDisplay');
 const voucherReferenceMessage=document.getElementById('voucherReferenceMessage');
 const paymentDetails=document.getElementById('expensePaymentDetails');
 const mayaTransactionReferenceLabel=document.getElementById('mayaTransactionReferenceLabel');
 const mayaTransactionReference=document.getElementById('mayaTransactionReference');
 const mayaReferenceValidationMessage=document.getElementById('mayaReferenceValidationMessage');
 const checkDuplicateValidationMessage=document.getElementById('checkDuplicateValidationMessage');
 const voucherReferenceNonce=document.querySelector('#recordExpenseForm [name="voucher_reference_nonce"]')?.value||'';
 const bankName=document.getElementById('bankName');
 const bankNameLabel=document.getElementById('bankNameLabel');
 const onlineProvider=document.getElementById('onlineProvider');
 const onlineProviderLabel=document.getElementById('onlineProviderLabel');
 const checkNumberLabel=document.getElementById('checkNumberLabel');
 const checkNumber=document.getElementById('checkNumber');
 let voucherReferenceRequest=0;
 let paymentReferenceRequest=0;
 let paymentReferenceTimer=null;
 function updateConditionalPaymentFields(){
  if(!paymentMethod)return;
  const type=paymentMethod.value;
  if(type!=='Check Voucher'&&bankName)bankName.value='';
  if(type!=='Online'&&onlineProvider)onlineProvider.value='';
  const isCheckVoucher=type==='Check Voucher';
  const isMayaBankVoucher=isCheckVoucher&&bankName?.value==='Maya';
  const isOnlineMaya=type==='Online'&&onlineProvider?.value==='Maya';
  const isMayaPayment=type==='Maya'||isMayaBankVoucher||isOnlineMaya;
  const requiresCheckDetails=isCheckVoucher&&Boolean(bankName?.value)&&!isMayaBankVoucher;
  const requiresDate=type==='Cash Voucher'||requiresCheckDetails;
  if(expenseDateText)expenseDateText.textContent=isMayaPayment?'Transaction Date':'Expense Date';
  if(voucherDateLabel)voucherDateLabel.style.display=requiresDate?'grid':'none';
  if(voucherDateText)voucherDateText.textContent=requiresCheckDetails?'Check Date':'Voucher Date';
  if(voucherDate){voucherDate.required=requiresDate;if(!requiresDate)voucherDate.value='';}
  if(bankNameLabel)bankNameLabel.style.display=isCheckVoucher?'grid':'none';
  if(onlineProviderLabel)onlineProviderLabel.style.display=type==='Online'?'grid':'none';
  if(checkNumberLabel)checkNumberLabel.style.display=requiresCheckDetails?'grid':'none';
  if(bankName)bankName.required=isCheckVoucher;
  if(onlineProvider)onlineProvider.required=type==='Online';
  if(checkNumber)checkNumber.required=requiresCheckDetails;
  if(!requiresCheckDetails){
   if(checkNumber){checkNumber.value='';checkNumber.setCustomValidity('');}
   if(checkDuplicateValidationMessage){checkDuplicateValidationMessage.hidden=true;checkDuplicateValidationMessage.textContent='';}
  }
  if(mayaTransactionReferenceLabel)mayaTransactionReferenceLabel.style.display=isMayaPayment?'grid':'none';
  if(mayaTransactionReference){
   mayaTransactionReference.required=isMayaPayment;
   if(!isMayaPayment){mayaTransactionReference.value='';mayaTransactionReference.setCustomValidity('');}
  }
  if(!isMayaPayment&&mayaReferenceValidationMessage){mayaReferenceValidationMessage.hidden=true;mayaReferenceValidationMessage.textContent='';}
  arrangePaymentDetails(type,isMayaBankVoucher,requiresCheckDetails);
  refreshExpenseFieldIndicators();
 }
 function arrangePaymentDetails(type,isMayaBankVoucher,requiresCheckDetails){
  if(!paymentDetails)return;
  let orderedFields=[];
  if(type==='Cash Voucher'){
   orderedFields=[voucherDateLabel,referenceNumberLabel];
  }else if(type==='Check Voucher'){
   orderedFields=[bankNameLabel];
   if(isMayaBankVoucher)orderedFields.push(mayaTransactionReferenceLabel);
   if(requiresCheckDetails)orderedFields.push(voucherDateLabel,checkNumberLabel);
   orderedFields.push(referenceNumberLabel);
  }else if(type==='Online'){
   orderedFields=[onlineProviderLabel];
   if(isMayaBankVoucher||onlineProvider?.value==='Maya')orderedFields.push(mayaTransactionReferenceLabel);
  }
  orderedFields.filter(Boolean).forEach(field=>paymentDetails.appendChild(field));
  const hasVisibleField=orderedFields.some(field=>field.style.display!=='none');
  paymentDetails.style.display=hasVisibleField?'grid':'none';
 }
 function clearPaymentReferenceValidation(){
  paymentReferenceRequest++;
  if(paymentReferenceTimer)clearTimeout(paymentReferenceTimer);
  if(checkNumber)checkNumber.setCustomValidity('');
  if(mayaTransactionReference)mayaTransactionReference.setCustomValidity('');
  if(checkDuplicateValidationMessage){checkDuplicateValidationMessage.hidden=true;checkDuplicateValidationMessage.textContent='';}
  if(mayaReferenceValidationMessage){mayaReferenceValidationMessage.hidden=true;mayaReferenceValidationMessage.textContent='';}
 }
 function schedulePaymentReferenceValidation(){
  if(paymentReferenceTimer)clearTimeout(paymentReferenceTimer);
  const requestId=++paymentReferenceRequest;
  if(checkNumber)checkNumber.setCustomValidity('');
  if(mayaTransactionReference)mayaTransactionReference.setCustomValidity('');
  const type=paymentMethod?.value||'';
  const isMayaPayment=(type==='Online'&&onlineProvider?.value==='Maya')||type==='Maya'||(type==='Check Voucher'&&bankName?.value==='Maya');
  let params=null,target=null,messageNode=null;
  if(isMayaPayment){
   const reference=mayaTransactionReference?.value.trim()||'';
   if(!reference){if(mayaReferenceValidationMessage){mayaReferenceValidationMessage.hidden=true;mayaReferenceValidationMessage.textContent='';}return;}
   params=new URLSearchParams({action:'validate_payment_reference',reference_type:'maya',payment_reference_number:reference});
   target=mayaTransactionReference;messageNode=mayaReferenceValidationMessage;
  }else if(type==='Check Voucher'&&bankName?.value&&bankName.value!=='Maya'){
   const number=checkNumber?.value.trim()||'';
   const bank=bankName.value;
   if(!bank||!number){if(checkDuplicateValidationMessage){checkDuplicateValidationMessage.hidden=true;checkDuplicateValidationMessage.textContent='';}return;}
   params=new URLSearchParams({action:'validate_payment_reference',reference_type:'check',bank_name:bank,check_number:number});
   target=checkNumber;messageNode=checkDuplicateValidationMessage;
  }else return;
  paymentReferenceTimer=setTimeout(()=>{
   fetch(new URL('expenses.php?'+params.toString(),window.location.href),{credentials:'same-origin',headers:{'Accept':'application/json'}})
    .then(response=>response.json().then(data=>({response,data})))
    .then(({response,data})=>{
     if(requestId!==paymentReferenceRequest)return;
     if(!response.ok)throw new Error(data.error||'Payment reference validation failed.');
     const duplicate=!data.available;
     if(target)target.setCustomValidity(duplicate?data.message:'');
     if(messageNode){messageNode.textContent=duplicate&&type==='Check Voucher'?'This check number has already been used for the selected bank. Please enter a different check number.':(data.message||'');messageNode.hidden=!duplicate;}
     if(duplicate&&type==='Check Voucher'){
      let modal=document.getElementById('duplicateCheckWarning');
      if(!modal){modal=document.createElement('div');modal.className='modal show';modal.id='duplicateCheckWarning';modal.setAttribute('role','alertdialog');modal.setAttribute('aria-modal','true');modal.innerHTML='<div class="modal-dialog"><div class="modal-header"><h2>Duplicate Check Number</h2><button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button></div><div class="modal-body"><p>This check number has already been used for the selected bank. Please enter a different check number.</p></div><div class="modal-footer"><button type="button" class="btn btn-primary" data-close-modal>OK</button></div></div>';document.body.appendChild(modal);modal.querySelectorAll('[data-close-modal]').forEach(button=>button.addEventListener('click',()=>{modal.classList.remove('show');modal.remove();}));}
     }
    })
    .catch(()=>{
     if(requestId!==paymentReferenceRequest)return;
     if(target)target.setCustomValidity('');
     if(messageNode){messageNode.textContent='Reference will be checked when you save.';messageNode.hidden=false;}
    });
  },250);
 }
 function updateVoucherFields(generateReference=true){
  if(!paymentMethod)return;
  const type=paymentMethod.value;
  const isVoucher=type==='Cash Voucher'||type==='Check Voucher';
  const needsCheckDate=type==='Check Voucher'&&bankName?.value!=='Maya'&&Boolean(bankName?.value);
  const requestId=generateReference?++voucherReferenceRequest:voucherReferenceRequest;
  if(expenseDate)expenseDate.readOnly=false;
  if(voucherDateLabel)voucherDateLabel.style.display=(type==='Cash Voucher'||needsCheckDate)?'grid':'none';
  if(voucherDateText)voucherDateText.textContent=needsCheckDate?'Check Date':'Voucher Date';
  if(voucherDate){voucherDate.required=type==='Cash Voucher'||needsCheckDate;if(!voucherDate.required)voucherDate.value='';}
  if(referenceNumberLabel)referenceNumberLabel.style.display=isVoucher?'grid':'none';
  if(generateReference){
   if(referenceNumber)referenceNumber.value='';
   if(referenceNumberDisplay)referenceNumberDisplay.textContent=isVoucher?'Generating automatically...':'';
  }
  if(!isVoucher&&bankName)bankName.value='';
  updateConditionalPaymentFields();
  refreshExpenseFieldIndicators();
  if(generateReference)clearPaymentReferenceValidation();
  if(voucherReferenceMessage){voucherReferenceMessage.hidden=true;voucherReferenceMessage.textContent='';}
  if(!isVoucher||!generateReference)return;
  if(voucherReferenceMessage){voucherReferenceMessage.textContent='Generating reference number...';voucherReferenceMessage.hidden=false;}
  const params=new URLSearchParams({action:'generate_voucher_reference',voucher_type:type,nonce:voucherReferenceNonce,api:'1'});
  const referenceUrl=new URL('expenses.php',window.location.href);referenceUrl.search=params.toString();
  fetch(referenceUrl,{credentials:'same-origin',headers:{'Accept':'application/json'}})
   .then(response=>response.text().then(body=>{
    let data={};const isJson=(response.headers.get('Content-Type')||'').toLowerCase().includes('application/json');
    if(isJson){try{data=JSON.parse(body);}catch(error){data={};}}
    return {response,data,isJson};
   }))
   .then(result=>{
    if(!result.isJson)throw new Error(`Voucher reference request returned a non-JSON response (HTTP ${result.response.status}). Refresh the page or ask an administrator to check the Expenses endpoint.`);
    if(!result.response.ok||!result.data.reference_number)throw new Error(result.data.error||`Voucher reference generation failed (HTTP ${result.response.status}).`);
    if(requestId!==voucherReferenceRequest||paymentMethod.value!==type)return;
    if(referenceNumber)referenceNumber.value=result.data.reference_number;
    if(referenceNumberDisplay)referenceNumberDisplay.textContent=result.data.reference_number;
    if(voucherReferenceMessage){voucherReferenceMessage.hidden=true;voucherReferenceMessage.textContent='';}
   })
   .catch(error=>{
    if(requestId!==voucherReferenceRequest||paymentMethod.value!==type)return;
    if(referenceNumberDisplay)referenceNumberDisplay.textContent='Reference unavailable';
    if(voucherReferenceMessage){voucherReferenceMessage.textContent=error.message||'Unable to generate a voucher reference.';voucherReferenceMessage.hidden=false;}
   });
 }
 paymentMethod?.addEventListener('change',updateVoucherFields);
 bankName?.addEventListener('change',()=>{updateVoucherFields(false);clearPaymentReferenceValidation();schedulePaymentReferenceValidation();});
 onlineProvider?.addEventListener('change',()=>{updateConditionalPaymentFields();clearPaymentReferenceValidation();schedulePaymentReferenceValidation();});
 [checkNumber,mayaTransactionReference].forEach(input=>{
  input?.addEventListener('input',schedulePaymentReferenceValidation);
  input?.addEventListener('change',schedulePaymentReferenceValidation);
 });
 updateVoucherFields();
 const expenseAmount=document.querySelector('#recordExpenseForm [name="amount"]');
 if(expenseAmount){
  expenseAmount.type='text';
  expenseAmount.inputMode='decimal';
  expenseAmount.removeAttribute('min');
  expenseAmount.removeAttribute('max');
  expenseAmount.maxLength=13;
  const amountNotice=document.createElement('small');
  amountNotice.className='validation-note expense-amount-validation';
  amountNotice.setAttribute('role','alert');
  amountNotice.hidden=true;
  expenseAmount.insertAdjacentElement('afterend',amountNotice);
  const format=/^\d{0,10}(?:\.\d{0,2})?$/;
  const showAmountError=message=>{amountNotice.textContent=message;amountNotice.hidden=false;};
  const clearAmountError=()=>{amountNotice.textContent='';amountNotice.hidden=true;};
  const amountError=()=>{
   const value=expenseAmount.value.trim();
   if(!value)return 'Enter a positive amount.';
   if(!/^\d{1,10}(?:\.\d{1,2})?$/.test(value))return 'Enter a valid amount with up to two decimal places.';
   if(Number(value)<=0)return 'Amount must be greater than zero.';
   return '';
  };
  expenseAmount.addEventListener('beforeinput',event=>{
   if(!event.data||!event.inputType?.startsWith('insert'))return;
   const start=expenseAmount.selectionStart??expenseAmount.value.length;
   const end=expenseAmount.selectionEnd??start;
   const next=expenseAmount.value.slice(0,start)+event.data+expenseAmount.value.slice(end);
   if(!format.test(next)){
    event.preventDefault();
    showAmountError(event.data.includes('-')?'Negative amounts are not allowed. Use digits and up to two decimal places.':'Use digits and up to two decimal places.');
   }
  });
  expenseAmount.addEventListener('input',()=>{
   if(!format.test(expenseAmount.value)){
    expenseAmount.value=expenseAmount.dataset.lastValid||'';
    showAmountError('Use digits and up to two decimal places.');
    return;
   }
   expenseAmount.dataset.lastValid=expenseAmount.value;
   const error=amountError();
   if(error)showAmountError(error);else clearAmountError();
  });
  expenseAmount.addEventListener('keydown',event=>{
   if(event.key==='-'||event.key==='+'||event.key==='e'||event.key==='E'){
    event.preventDefault();
    showAmountError(event.key==='-'?'Negative amounts are not allowed.':'Use digits and up to two decimal places.');
   }
  });
  document.getElementById('recordExpenseForm')?.addEventListener('submit',event=>{
   if(/^\.\d{1,2}$/.test(expenseAmount.value)) expenseAmount.value='0'+expenseAmount.value;
   if(amountError()){
    event.preventDefault();
    showAmountError(amountError());
    expenseAmount.focus();
   }
  });
 }
 function refreshExpenseFieldIndicators(){
  expenseForm?.querySelectorAll('label').forEach(label=>{
   const control=label.querySelector('input:not([type="hidden"]),select,textarea');
   if(!control)return;
   let title=label.querySelector(':scope > .expense-field-title');
   if(!title){
    title=document.createElement('span');
    title.className='expense-field-title';
    while(label.firstChild&&label.firstChild!==control)title.appendChild(label.firstChild);
    label.insertBefore(title,control);
   }
   title.querySelector('.expense-field-indicator')?.remove();
   const indicator=document.createElement('small');
   indicator.className='expense-field-indicator '+(control.required?'is-required':'is-optional');
   indicator.textContent=control.required?' *':' Optional';
   indicator.setAttribute('aria-hidden','true');
   title.appendChild(indicator);
   if(control.name==='amount')return;
   let feedback=label.querySelector('[data-expense-validation]');
   if(!feedback){
    feedback=document.createElement('small');
    feedback.dataset.expenseValidation='';
    feedback.className='validation-note expense-inline-validation';
    feedback.setAttribute('role','alert');
    feedback.hidden=true;
    control.insertAdjacentElement('afterend',feedback);
    const validate=()=>{
     const message=control.required&&!control.disabled&&!control.checkValidity()?(control.validationMessage||'This field is required.'):'';
     feedback.textContent=message;
     feedback.hidden=!message;
     control.classList.toggle('input-error',Boolean(message));
    };
    control.addEventListener('input',validate);
    control.addEventListener('change',validate);
    control.addEventListener('blur',validate);
   }
  });
 }
 refreshExpenseFieldIndicators();
 expenseForm?.addEventListener('change',refreshExpenseFieldIndicators);
 const expenseConfirmationModal=document.getElementById('confirmExpenseModal');
 const expenseConfirmationDetails=document.getElementById('expenseConfirmationDetails');
 const expenseConfirmSaveButton=document.getElementById('confirmExpenseSaveButton');
 const expenseBackToEditButton=document.getElementById('expenseBackToEditButton');
 function selectedExpenseLabel(control){return control?.selectedOptions?.[0]?.textContent?.trim()||control?.value?.trim()||'';}
 function showExpenseConfirmation(){
  if(!expenseConfirmationModal||!expenseConfirmationDetails||!expenseForm)return;
  const currencySymbol=expenseConfirmationModal.dataset.currencySymbol||'';
  const categoryValue=category?.value==='Others'
   ? (customCatInput?.value.trim()?`Others: ${customCatInput.value.trim()}`:'Others')
   : selectedExpenseLabel(category);
  const fields=[
   ['Expense Date',expenseDate?.value||''],
   ['Classification',selectedExpenseLabel(classSelect)],
   ['Category',categoryValue],
   ['Payee / Vendor',document.getElementById('recordExpenseForm')?.elements.payee?.value||''],
   ['Amount',`${currencySymbol}${expenseAmount?.value||''}`],
   ['Payment Method',selectedExpenseLabel(paymentMethod)],
   ['Voucher Date',voucherDateLabel?.style.display!=='none'?(voucherDate?.value||''): ''],
   ['Bank Name',bankNameLabel?.style.display!=='none'?(bankName?.value||''): ''],
   ['Check Number',checkNumberLabel?.style.display!=='none'?(checkNumber?.value||''): ''],
   ['Transaction Reference',mayaTransactionReferenceLabel?.style.display!=='none'?(mayaTransactionReference?.value||''): ''],
   ['Reference Number',referenceNumberLabel?.style.display!=='none'?(referenceNumber?.value||''): ''],
   ['Description / Purpose',expenseForm.elements.description?.value||'']
  ].filter(([,value])=>String(value).trim()!=='');
  expenseConfirmationDetails.replaceChildren();
  fields.forEach(([label,value])=>{
   const item=document.createElement('div');
   const title=document.createElement('dt');
   const detail=document.createElement('dd');
   title.textContent=label;
   detail.textContent=String(value);
   item.append(title,detail);
   expenseConfirmationDetails.appendChild(item);
  });
  expenseConfirmationModal.classList.add('show');
  expenseConfirmationModal.setAttribute('aria-hidden','false');
  expenseConfirmSaveButton?.focus();
 }
 expenseBackToEditButton?.addEventListener('click',()=>{
  expenseConfirmationModal?.classList.remove('show');
  expenseConfirmationModal?.setAttribute('aria-hidden','true');
  expenseForm?.querySelector('button[type="submit"]')?.focus();
 });
 expenseConfirmSaveButton?.addEventListener('click',()=>{
  if(!expenseForm||expenseConfirmSaveButton.disabled)return;
  expenseConfirmSaveButton.disabled=true;
  expenseForm.dataset.expenseConfirmationApproved='true';
  const saveButton=expenseForm.querySelector('button[type="submit"]');
  if(expenseForm.requestSubmit)expenseForm.requestSubmit(saveButton||undefined);
  else expenseForm.submit();
 });
 expenseForm?.addEventListener('submit',event=>{
  const missing=Array.from(expenseForm.querySelectorAll('input,select,textarea')).find(control=>control.required&&!control.disabled&&!control.checkValidity());
  if(missing){
   event.preventDefault();
   const feedback=missing.closest('label')?.querySelector('[data-expense-validation]');
   if(feedback){feedback.textContent=missing.validationMessage||'This field is required.';feedback.hidden=false;}
   missing.classList.add('input-error');
   missing.focus();
   return;
  }
  if(expenseForm.dataset.expenseConfirmationApproved==='true'){
   delete expenseForm.dataset.expenseConfirmationApproved;
   return;
  }
  event.preventDefault();
  showExpenseConfirmation();
 });
 const customCatWrap = document.getElementById('expenseCustomCategoryWrap');
 const customCatInput = document.getElementById('expenseCustomCategory');
 function checkOthersCategory() {
  if (!customCatWrap) return;
  if (category?.value === 'Others') {
   customCatWrap.style.display = 'block';
   if (customCatInput) customCatInput.required = true;
  } else {
   customCatWrap.style.display = 'none';
   if (customCatInput) { customCatInput.required = false; customCatInput.value = ''; }
  }
 }
 category?.addEventListener('change', checkOthersCategory);
 if(category)category.disabled=!classSelect?.value;
 classSelect?.addEventListener('change',()=>{category.replaceChildren(new Option('Choose a category',''));(window.expenseCategories[classSelect.value]||[]).forEach(c=>category.add(new Option(c,c)));category.disabled=!classSelect.value;checkOthersCategory();});

 const openExpenseDetails = row => {
  if(!row)return;
  let details;
  try{details=JSON.parse(row.dataset.viewExpense||'{}');}catch(error){return;}
  const detailFields={
   expenseDetailSourceType:details.source_type==='inventory_purchase'?'Inventory Purchase':details.source_type==='journal'?'General Ledger':'Expense',
   expenseDetailHighlightDate:details.expense_date,
   expenseDetailDate:details.expense_date,
   expenseDetailVoucherDate:details.voucher_date,
   expenseDetailClassification:details.classification,
   expenseDetailCategory:details.category,
   expenseDetailPayee:details.payee,
   expenseDetailPayment:details.payment_method,
   expenseDetailReference:details.reference,
   expenseDetailAmount:details.amount,
   expenseDetailPurchaseOrder:details.po_number,
   expenseDetailReceiptReference:details.receipt_reference,
   expenseDetailDescription:details.description,
   expenseDetailVoidReason:details.void_reason
  };
  Object.entries(detailFields).forEach(([id,value])=>{
   const field=document.getElementById(id);
   if(field)field.textContent=value||'—';
  });
  const statusField=document.getElementById('expenseDetailStatus');
  const voidSection=document.getElementById('expenseDetailVoidSection');
  const isVoided=String(details.status||'').trim().toLowerCase()==='voided';
  const isReversal=String(details.status||'').trim().toLowerCase()==='reversal';
  if(statusField){
   statusField.textContent=details.status||'—';
   statusField.className=`status-pill expense-details-status ${isReversal?'status-reversal':(isVoided?'status-cancelled':'status-posted')}`;
   statusField.hidden=!details.status;
  }
  if(voidSection)voidSection.hidden=!isVoided;
  open(document.getElementById('expenseDetailsModal'));
 };
 document.addEventListener('click',event=>{
  const row=event.target.closest('tr.expense-record-row[data-view-expense]');
  if(!row||event.target.closest('button,a,input,select,textarea,[data-void-expense]'))return;
  openExpenseDetails(row);
 });
 document.addEventListener('keydown',event=>{
  const row=event.target.closest('tr.expense-record-row[data-view-expense]');
  if(!row||event.target!==row||!['Enter',' '].includes(event.key))return;
  event.preventDefault();
  openExpenseDetails(row);
 });
 document.addEventListener('click',event=>{
  const button=event.target.closest('[data-void-expense]');
  if(!button)return;
  document.getElementById('voidExpenseId').value=button.dataset.voidExpense;
  document.getElementById('voidExpenseLabel').textContent=button.dataset.expenseLabel;
  open(document.getElementById('voidExpenseModal'));
 });
 document.querySelectorAll('.password-toggle-btn').forEach(btn=>{btn.addEventListener('click',function(event){event.preventDefault();const wrap=this.closest('.password-field-wrapper');if(!wrap)return;const inp=wrap.querySelector('input');if(!inp)return;const isPass=inp.type==='password';inp.type=isPass?'text':'password';const label=isPass?'Hide Security PIN':'Show Security PIN';this.setAttribute('aria-label',label);this.setAttribute('title',label);const show=this.querySelector('.eye-show'),hide=this.querySelector('.eye-hide');if(show&&hide){show.style.display=isPass?'none':'block';hide.style.display=isPass?'block':'none';}});});
 ['recordExpenseForm','voidExpenseForm'].forEach(id=>document.getElementById(id)?.addEventListener('submit',function(e){if(e.defaultPrevented)return;const btn=this.querySelector('button[type=submit]');if(btn){btn.disabled=true;btn.textContent='Saving…'}}));

 // -------------------------------------------------------------
 // Expense report filtering and exports use the same visible rows.
 // -------------------------------------------------------------
 const reportMode=document.getElementById('expenseReportMode');
 const reportDateField=document.getElementById('expenseReportDateField');
 const reportDate=document.getElementById('expenseReportDate');
 const reportRangeFields=document.getElementById('expenseReportRangeFields');
 const reportFrom=document.getElementById('expenseReportFrom');
 const reportTo=document.getElementById('expenseReportTo');
 const reportWeekField=document.getElementById('expenseReportWeekField');
 const reportWeek=document.getElementById('expenseReportWeek');
 const reportYear=document.getElementById('expenseReportYear');
 const reportMonthField=document.getElementById('expenseReportMonthField');
 const reportMonth=document.getElementById('expenseReportMonth');
 const generateReportButton=document.getElementById('generateExpenseReport');
 const reportError=document.getElementById('expenseReportError');
 const reportPeriod=document.getElementById('expenseReportPeriod');
 const reportTransactions=document.getElementById('expenseReportTransactions');
 const reportTable=document.getElementById('expenseReportTable');
 const reportExportToggle=document.getElementById('expenseReportExportToggle');
 const reportPrintButton=document.getElementById('expensePrint');
 const reportCsvButton=document.getElementById('expenseExport');
 let expenseReportGenerated=false;
 let expenseReportTotals={cash:0,card:0,online:0,total:0,count:0};

 function updateExpenseReportMode(){
  const mode=reportMode?.value||'all';
  if(reportDateField)reportDateField.hidden=mode!=='date';
  if(reportRangeFields)reportRangeFields.hidden=mode!=='range';
  if(reportWeekField)reportWeekField.hidden=mode!=='week';
  if(reportYear)reportYear.parentElement.hidden=mode!=='year';
  if(reportMonthField)reportMonthField.hidden=mode!=='month';
 }
 function expenseReportExportsAvailable(available){
  if(reportExportToggle)reportExportToggle.disabled=!available;
  if(reportPrintButton)reportPrintButton.disabled=!available;
  if(reportCsvButton)reportCsvButton.disabled=!available;
 }
 function resetExpenseReport(){
  expenseReportGenerated=false;
  expenseReportTotals={cash:0,card:0,online:0,total:0,count:0};
  if(reportPeriod)reportPeriod.textContent='Generate report to view period';
  if(reportTransactions)reportTransactions.textContent='0';
  if(reportError){reportError.hidden=true;reportError.textContent='';}
  expenseReportExportsAvailable(false);
  reportTable?.querySelectorAll('tbody tr[data-expense-report-row]').forEach(row=>{row.hidden=true;});
  const emptyRow=reportTable?.querySelector('tbody tr.expense-report-empty');
  if(emptyRow)emptyRow.hidden=false;
 }
 function validExpenseReportDate(value){
  if(!/^\d{4}-\d{2}-\d{2}$/.test(value||''))return false;
  const [year,month,day]=value.split('-').map(Number);
  const date=new Date(year,month-1,day);
  return date.getFullYear()===year&&date.getMonth()===month-1&&date.getDate()===day;
 }
 function expenseReportDateLabel(value){return window.KatungganSettings.formatDate(value);}
 function expenseReportRange(){
  const mode=reportMode?.value||'all';
  if(mode==='all')return {start:'',end:'',label:'All Dates'};
  if(mode==='date'){
   const date=reportDate?.value||'';
   return validExpenseReportDate(date)?{start:date,end:date,label:expenseReportDateLabel(date)}:null;
  }
  if(mode==='range'){
   const start=reportFrom?.value||'';
   const end=reportTo?.value||'';
   if(!validExpenseReportDate(start)||!validExpenseReportDate(end)||start>end)return null;
   const label=start===end?expenseReportDateLabel(start):expenseReportDateLabel(start)+' to '+expenseReportDateLabel(end);
   return {start,end,label};
  }
  if(mode==='week'){
   const selected=reportWeek?.value||'';
   if(!validExpenseReportDate(selected))return null;
   const [year,month,day]=selected.split('-').map(Number);
   const startDate=new Date(year,month-1,day);
   startDate.setDate(startDate.getDate()-((startDate.getDay()+6)%7));
   const endDate=new Date(startDate);endDate.setDate(endDate.getDate()+6);
   const toISO=date=>[date.getFullYear(),String(date.getMonth()+1).padStart(2,'0'),String(date.getDate()).padStart(2,'0')].join('-');
   const start=toISO(startDate),end=toISO(endDate);
   return {start,end,label:expenseReportDateLabel(start)+' to '+expenseReportDateLabel(end)};
  }
  if(mode==='year'){
   const year=reportYear.value;
   return /^[1-9]\d{3}$/.test(year)?{start:year+'-01-01',end:year+'-12-31',label:year}:null;
  }
  const selected=reportMonth?.value||'';
  if(!/^\d{4}-\d{2}$/.test(selected))return null;
  const [year,month]=selected.split('-').map(Number);
  return {start:selected+'-01',end:selected+'-'+String(new Date(year,month,0).getDate()).padStart(2,'0'),label:new Date(year,month-1,1).toLocaleDateString('en-US',{month:'long',year:'numeric'})};
 }
 function generateExpenseReport(){
  const range=expenseReportRange();
  if(!range){
   resetExpenseReport();
   if(reportError){reportError.textContent='Choose a valid date period.';reportError.hidden=false;}
   return;
  }
  let cash=0,card=0,online=0,total=0;
  const journals=new Set();
  const rows=Array.from(reportTable?.querySelectorAll('tbody tr[data-expense-report-row]')||[]);
  rows.forEach(row=>{
   const date=row.dataset.date||'';
   const visible=(!range.start||date>=range.start)&&(!range.end||date<=range.end);
   row.hidden=!visible;
   if(!visible)return;
   cash+=Number(row.dataset.cash)||0;card+=Number(row.dataset.card)||0;online+=Number(row.dataset.online)||0;total+=Number(row.dataset.total)||0;journals.add(row.dataset.journal);
  });
  const count=journals.size;
  let emptyRow=reportTable?.querySelector('tbody tr.expense-report-empty');
  if(!emptyRow&&reportTable){emptyRow=document.createElement('tr');emptyRow.className='expense-report-empty';emptyRow.innerHTML='<td colspan="8" class="empty-state">No records match this report period.</td>';reportTable.querySelector('tbody')?.appendChild(emptyRow);}
  if(emptyRow)emptyRow.hidden=count>0;
  expenseReportTotals={cash,card,online,total,count};
  expenseReportGenerated=true;
  if(reportPeriod)reportPeriod.textContent=range.label;
  if(reportTransactions)reportTransactions.textContent=String(count);
  if(reportError){reportError.hidden=true;reportError.textContent='';}
  expenseReportExportsAvailable(count>0);
 }
 reportMode?.addEventListener('change',function(){updateExpenseReportMode();resetExpenseReport();});
 [reportDate,reportFrom,reportTo,reportWeek,reportMonth,reportYear].forEach(field=>field?.addEventListener('change',resetExpenseReport));
 generateReportButton?.addEventListener('click',generateExpenseReport);
 updateExpenseReportMode();
 generateExpenseReport();

 function visibleExpenseReportRows(){
  if(!expenseReportGenerated)return [];
  return Array.from(reportTable?.querySelectorAll('tbody tr[data-expense-report-row]')||[]).filter(row=>!row.hidden);
 }
 function formatExpenseReportMoney(value){return window.KatungganSettings.formatCurrency(value);}
 function expenseReportTableClone(){
  const clone=reportTable?.cloneNode(true);
  if(!clone)return null;
  clone.classList.add('expense-report-print-table');
  clone.querySelectorAll('tbody tr[hidden]').forEach(row=>row.remove());
  clone.querySelector('tfoot')?.remove();
  const foot=document.createElement('tfoot');
  const row=document.createElement('tr');row.className='total-row';
  row.innerHTML='<td colspan="3"><strong>TOTAL ('+expenseReportTotals.count+' transactions)</strong></td>'+[expenseReportTotals.cash,expenseReportTotals.card,expenseReportTotals.online,expenseReportTotals.total].map(value=>'<td class="numeric"><strong>'+formatExpenseReportMoney(value)+'</strong></td>').join('')+'<td></td>';
  foot.appendChild(row);clone.appendChild(foot);return clone;
 }
 document.getElementById('expensePrint')?.addEventListener('click',()=>{
  const tableClone=expenseReportTableClone();
  if(!tableClone||!expenseReportGenerated||!expenseReportTotals.count)return;
  window.KatungganPlainPrint?.({title:'EXPENSES & COST OF SERVICES REPORT',subtitle:'Expenses grouped by payment method',period:reportPeriod?.textContent||'All Dates',orientation:'landscape',tableHtml:tableClone.outerHTML,meta:[{label:'Transactions',value:String(expenseReportTotals.count)}]});
 });
 document.getElementById('expenseExport')?.addEventListener('click',()=>{
  if(!expenseReportGenerated||!expenseReportTotals.count)return;
  const periodText=reportPeriod?.textContent||'All Dates';
  const escapeCsv=value=>'"'+String(value??'').replace(/"/g,'""')+'"';
  const currencyLabel=window.KatungganSettings.currencySymbol||'';
  const rows=[[window.KatungganSettings.businessName+' - Expenses & Cost of Services Report'],['Currency',window.KatungganSettings.currencyCode],['Reporting Period',periodText],['Transactions',String(expenseReportTotals.count)],[],['Date','Control Number(s)','Description',`Cash (${currencyLabel})`,`Card (${currencyLabel})`,`Online (${currencyLabel})`,`Total (${currencyLabel})`,'Remarks']];
  visibleExpenseReportRows().forEach(row=>rows.push(Array.from(row.cells).map((cell,index)=>index>=3&&index<=6?Number(cell.textContent.replace(/[^0-9.-]/g,'' )||0).toFixed(2):cell.textContent.trim())));
  rows.push(['TOTAL','','',expenseReportTotals.cash.toFixed(2),expenseReportTotals.card.toFixed(2),expenseReportTotals.online.toFixed(2),expenseReportTotals.total.toFixed(2),'']);
  const content='\uFEFF'+rows.map(row=>row.map(escapeCsv).join(',')).join('\r\n');
  const url=URL.createObjectURL(new Blob([content],{type:'text/csv;charset=utf-8;'}));
  const link=document.createElement('a');link.href=url;link.download='Katunggan_Expenses_'+periodText.replace(/[^a-zA-Z0-9_-]+/g,'_')+'.csv';document.body.appendChild(link);link.click();link.remove();window.setTimeout(()=>URL.revokeObjectURL(url),1000);
 });
});
