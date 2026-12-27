document.addEventListener('DOMContentLoaded',function(){
 const open=m=>{if(m){m.classList.add('show');m.setAttribute('aria-hidden','false')}};
 const close=m=>{if(m){m.classList.remove('show');m.setAttribute('aria-hidden','true')}};
 document.querySelectorAll('[data-open-modal]').forEach(b=>b.addEventListener('click',()=>open(document.getElementById(b.dataset.openModal))));
 document.querySelectorAll('[data-close-modal]').forEach(b=>b.addEventListener('click',()=>close(b.closest('.modal'))));
 document.querySelectorAll('.modal').forEach(m=>m.addEventListener('click',e=>{if(e.target===m)close(m)}));
 document.addEventListener('keydown',e=>{if(e.key==='Escape')document.querySelectorAll('.modal.show').forEach(close)});
 const classSelect=document.getElementById('expenseClassification'), category=document.getElementById('expenseCategory');
 const expenseDate=document.getElementById('expenseDate');
 const expenseDateText=document.getElementById('expenseDateText');
 const voucherDateLabel=document.getElementById('voucherDateLabel');
 const voucherDate=document.getElementById('voucherDate');
 const voucherDateText=document.getElementById('voucherDateText');
 const paymentMethod=document.getElementById('paymentMethod');
 const referenceNumberLabel=document.getElementById('referenceNumberLabel');
 const referenceNumber=document.getElementById('referenceNumber');
 const voucherReferenceMessage=document.getElementById('voucherReferenceMessage');
 const mayaPaymentAccountLabel=document.getElementById('mayaPaymentAccountLabel');
 const mayaTransactionReferenceLabel=document.getElementById('mayaTransactionReferenceLabel');
 const mayaTransactionReference=document.getElementById('mayaTransactionReference');
 const mayaReferenceValidationMessage=document.getElementById('mayaReferenceValidationMessage');
 const checkDuplicateValidationMessage=document.getElementById('checkDuplicateValidationMessage');
 const voucherReferenceNonce=document.querySelector('#recordExpenseForm [name="voucher_reference_nonce"]')?.value||'';
 const bankName=document.getElementById('bankName');
 const bankNameLabel=document.getElementById('bankNameLabel');
 const otherBankNameLabel=document.getElementById('otherBankNameLabel');
 const otherBankName=document.getElementById('otherBankName');
 const bankAccountLabel=document.getElementById('bankAccountLabel');
 const checkNumberLabel=document.getElementById('checkNumberLabel');
 const bankAccountNumber=document.getElementById('bankAccountNumber');
 const checkNumber=document.getElementById('checkNumber');
 let voucherReferenceRequest=0;
 let paymentReferenceRequest=0;
 let paymentReferenceTimer=null;
 function updateOtherBankField(){
  const show=paymentMethod?.value==='Check Voucher'&&bankName?.value==='Others';
  if(otherBankNameLabel)otherBankNameLabel.style.display=show?'grid':'none';
  if(otherBankName)otherBankName.required=show;
  if(!show&&otherBankName)otherBankName.value='';
 }
 function updateConditionalPaymentFields(){
  if(!paymentMethod)return;
  const type=paymentMethod.value;
  if(type!=='Check Voucher'&&bankName)bankName.value='';
  const isCheckVoucher=type==='Check Voucher';
  const isMayaBankVoucher=isCheckVoucher&&bankName?.value==='Maya';
  const isMayaPayment=type==='Maya'||isMayaBankVoucher;
  const requiresCheckDetails=isCheckVoucher&&Boolean(bankName?.value)&&!isMayaBankVoucher;
  const requiresDate=type==='Cash Voucher'||requiresCheckDetails;
  if(expenseDateText)expenseDateText.textContent=isMayaPayment?'Transaction Date':'Expense Date';
  if(voucherDateLabel)voucherDateLabel.style.display=requiresDate?'grid':'none';
  if(voucherDateText)voucherDateText.textContent=requiresCheckDetails?'Check Date':'Voucher Date';
  if(voucherDate){voucherDate.required=requiresDate;if(!requiresDate)voucherDate.value='';}
  if(bankNameLabel)bankNameLabel.style.display=isCheckVoucher?'grid':'none';
  if(bankAccountLabel)bankAccountLabel.style.display=requiresCheckDetails?'grid':'none';
  if(checkNumberLabel)checkNumberLabel.style.display=requiresCheckDetails?'grid':'none';
  if(bankName)bankName.required=isCheckVoucher;
  if(bankAccountNumber)bankAccountNumber.required=requiresCheckDetails;
  if(checkNumber)checkNumber.required=requiresCheckDetails;
  if(!requiresCheckDetails){
   if(bankAccountNumber){bankAccountNumber.value='';bankAccountNumber.setCustomValidity('');}
   if(checkNumber){checkNumber.value='';checkNumber.setCustomValidity('');}
   if(checkDuplicateValidationMessage){checkDuplicateValidationMessage.hidden=true;checkDuplicateValidationMessage.textContent='';}
  }
  if(mayaPaymentAccountLabel)mayaPaymentAccountLabel.style.display=isMayaPayment?'grid':'none';
  if(mayaTransactionReferenceLabel)mayaTransactionReferenceLabel.style.display=isMayaPayment?'grid':'none';
  if(mayaTransactionReference){
   mayaTransactionReference.required=isMayaPayment;
   if(!isMayaPayment){mayaTransactionReference.value='';mayaTransactionReference.setCustomValidity('');}
  }
  if(!isMayaPayment&&mayaReferenceValidationMessage){mayaReferenceValidationMessage.hidden=true;mayaReferenceValidationMessage.textContent='';}
  updateOtherBankField();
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
  const isMayaPayment=type==='Maya'||(type==='Check Voucher'&&bankName?.value==='Maya');
  let params=null,target=null,messageNode=null;
  if(isMayaPayment){
   const reference=mayaTransactionReference?.value.trim()||'';
   if(!reference){if(mayaReferenceValidationMessage){mayaReferenceValidationMessage.hidden=true;mayaReferenceValidationMessage.textContent='';}return;}
   params=new URLSearchParams({action:'validate_payment_reference',reference_type:'maya',payment_reference_number:reference});
   target=mayaTransactionReference;messageNode=mayaReferenceValidationMessage;
  }else if(type==='Check Voucher'&&bankName?.value&&bankName.value!=='Maya'){
   const account=bankAccountNumber?.value.trim()||'';
   const number=checkNumber?.value.trim()||'';
   const bank=bankName.value==='Others'?(otherBankName?.value.trim()||''):bankName.value;
   if(!bank||!account||!number){if(checkDuplicateValidationMessage){checkDuplicateValidationMessage.hidden=true;checkDuplicateValidationMessage.textContent='';}return;}
   params=new URLSearchParams({action:'validate_payment_reference',reference_type:'check',bank_name:bank,bank_account_number:account,check_number:number});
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
     if(messageNode){messageNode.textContent=data.message||'';messageNode.hidden=!duplicate;}
    })
    .catch(()=>{
     if(requestId!==paymentReferenceRequest)return;
     if(target)target.setCustomValidity('');
     if(messageNode){messageNode.textContent='Reference will be checked when you save.';messageNode.hidden=false;}
    });
  },250);
 }
 function updateVoucherFields(){
  if(!paymentMethod)return;
  const type=paymentMethod.value;
  const isVoucher=type==='Cash Voucher'||type==='Check Voucher';
  const needsCheckDate=type==='Check Voucher'&&bankName?.value!=='Maya'&&Boolean(bankName?.value);
  const requestId=++voucherReferenceRequest;
  if(expenseDate)expenseDate.readOnly=false;
  if(voucherDateLabel)voucherDateLabel.style.display=(type==='Cash Voucher'||needsCheckDate)?'grid':'none';
  if(voucherDateText)voucherDateText.textContent=needsCheckDate?'Check Date':'Voucher Date';
  if(voucherDate){voucherDate.required=type==='Cash Voucher'||needsCheckDate;if(!voucherDate.required)voucherDate.value='';}
  if(referenceNumberLabel)referenceNumberLabel.style.display=isVoucher?'grid':'none';
  if(referenceNumber){referenceNumber.readOnly=true;referenceNumber.required=isVoucher;referenceNumber.placeholder='Generated automatically';referenceNumber.value='';}
  if(!isVoucher&&bankName)bankName.value='';
  updateConditionalPaymentFields();
  clearPaymentReferenceValidation();
  if(voucherReferenceMessage){voucherReferenceMessage.hidden=true;voucherReferenceMessage.textContent='';}
  if(!isVoucher)return;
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
    if(voucherReferenceMessage){voucherReferenceMessage.hidden=true;voucherReferenceMessage.textContent='';}
   })
   .catch(error=>{
    if(requestId!==voucherReferenceRequest||paymentMethod.value!==type)return;
    if(voucherReferenceMessage){voucherReferenceMessage.textContent=error.message||'Unable to generate a voucher reference.';voucherReferenceMessage.hidden=false;}
   });
 }
 paymentMethod?.addEventListener('change',updateVoucherFields);
 bankName?.addEventListener('change',()=>{updateConditionalPaymentFields();clearPaymentReferenceValidation();schedulePaymentReferenceValidation();});
 [bankAccountNumber,checkNumber,otherBankName,mayaTransactionReference].forEach(input=>{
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
  amountNotice.className='expense-amount-validation';
  amountNotice.setAttribute('role','alert');
  amountNotice.hidden=true;
  expenseAmount.insertAdjacentElement('afterend',amountNotice);
  const format=/^\d{0,10}(?:\.\d{0,2})?$/;
  const showAmountError=message=>{amountNotice.textContent=message;amountNotice.hidden=false;};
  const clearAmountError=()=>{amountNotice.textContent='';amountNotice.hidden=true;};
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
   clearAmountError();
  });
  expenseAmount.addEventListener('keydown',event=>{
   if(event.key==='-'||event.key==='+'||event.key==='e'||event.key==='E'){
    event.preventDefault();
    showAmountError(event.key==='-'?'Negative amounts are not allowed.':'Use digits and up to two decimal places.');
   }
  });
  document.getElementById('recordExpenseForm')?.addEventListener('submit',event=>{
   if(/^\.\d{1,2}$/.test(expenseAmount.value)) expenseAmount.value='0'+expenseAmount.value;
   if(!/^\d{1,10}(?:\.\d{1,2})?$/.test(expenseAmount.value)){
    event.preventDefault();
    showAmountError('Enter a non-negative amount with up to two decimal places.');
    expenseAmount.focus();
   }
  });
 }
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

 document.querySelectorAll('[data-void-expense]').forEach(b=>b.addEventListener('click',()=>{document.getElementById('voidExpenseId').value=b.dataset.voidExpense;document.getElementById('voidExpenseLabel').textContent=b.dataset.expenseLabel;open(document.getElementById('voidExpenseModal'))}));
 document.querySelectorAll('.password-toggle-btn').forEach(btn=>{btn.addEventListener('click',function(){const wrap=this.closest('.password-field-wrapper');if(!wrap)return;const inp=wrap.querySelector('input');if(!inp)return;const isPass=inp.type==='password';inp.type=isPass?'text':'password';const show=this.querySelector('.eye-show'),hide=this.querySelector('.eye-hide');if(show&&hide){show.style.display=isPass?'none':'block';hide.style.display=isPass?'block':'none';}});});
 ['recordExpenseForm','voidExpenseForm'].forEach(id=>document.getElementById(id)?.addEventListener('submit',function(e){if(e.defaultPrevented)return;const btn=this.querySelector('button[type=submit]');if(btn){btn.disabled=true;btn.textContent='Saving…'}}));

 // -------------------------------------------------------------
 // Plain Report Print & Clean CSV Export (Only 2 buttons)
 // -------------------------------------------------------------
 const expenseReportExportToggle = document.getElementById('expenseReportExportToggle');
 const expenseReportExportMenu = document.getElementById('expenseReportExportMenu');

 function closeExpenseReportExportMenu() {
  if (!expenseReportExportMenu || !expenseReportExportToggle) return;
  expenseReportExportMenu.hidden = true;
  expenseReportExportToggle.setAttribute('aria-expanded', 'false');
 }

 expenseReportExportToggle?.addEventListener('click', () => {
  if (!expenseReportExportMenu) return;
  const isOpening = expenseReportExportMenu.hidden;
  expenseReportExportMenu.hidden = !isOpening;
  expenseReportExportToggle.setAttribute('aria-expanded', isOpening ? 'true' : 'false');
  if (isOpening) expenseReportExportMenu.querySelector('button:not(:disabled)')?.focus();
 });

 document.addEventListener('click', event => {
  if (!event.target.closest('.report-export-menu-wrap')) closeExpenseReportExportMenu();
 });

 document.addEventListener('keydown', event => {
  if (event.key === 'Escape' && expenseReportExportMenu && !expenseReportExportMenu.hidden) {
   closeExpenseReportExportMenu();
   expenseReportExportToggle?.focus();
   return;
  }
  if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key) || !expenseReportExportMenu || expenseReportExportMenu.hidden) return;
  if (!expenseReportExportMenu.contains(document.activeElement)) return;
  const items = Array.from(expenseReportExportMenu.querySelectorAll('button:not(:disabled)'));
  if (!items.length) return;
  event.preventDefault();
  const currentIndex = items.indexOf(document.activeElement);
  const nextIndex = event.key === 'Home' ? 0
   : event.key === 'End' ? items.length - 1
    : event.key === 'ArrowDown' ? (currentIndex + 1 + items.length) % items.length
     : (currentIndex - 1 + items.length) % items.length;
  items[nextIndex]?.focus();
 });

 document.getElementById('expensePrint')?.addEventListener('click', () => {
  const printTable = document.querySelector('.expenses-report-preview table');
  if (!printTable) return;
  const periodText = document.querySelector('.expense-report-period')?.textContent || document.querySelector('#expenseReportsModal .modal-body > p')?.textContent || 'All dates';

  // Compute table total if not already present
  const tableClone = printTable.cloneNode(true);
  const rows = tableClone.querySelectorAll('tbody tr:not(:has(.empty-state))');
  let totalDisbursements = 0;
  let inventoryPurchasesSubtotal = 0;
  let expenseRecordCount = 0;
  let inventoryPurchaseCount = 0;
  rows.forEach(r => {
    const amtCell = r.querySelector('td.numeric');
    if (amtCell) {
      const val = Number(amtCell.textContent.replace(/[^0-9.-]+/g, '')) || 0;
      if (r.dataset.sourceType === 'inventory_purchase') {
        inventoryPurchasesSubtotal += val;
        inventoryPurchaseCount++;
      } else {
        totalDisbursements += val;
        expenseRecordCount++;
      }
    }
  });

  if (rows.length && !tableClone.querySelector('tfoot')) {
    const tfoot = document.createElement('tfoot');
    tfoot.innerHTML = `
      <tr class="total-row">
        <td colspan="7"><strong>TOTAL RECORDED DISBURSEMENTS (${expenseRecordCount} expense records)</strong></td>
        <td class="numeric"><strong>₱${totalDisbursements.toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</strong></td>
      </tr>
    `;
    if (inventoryPurchaseCount > 0) {
      const inventorySubtotalRow = document.createElement('tr');
      inventorySubtotalRow.className = 'total-row';
      inventorySubtotalRow.innerHTML = `
        <td colspan="7"><strong>INVENTORY PURCHASES SUBTOTAL (MONITORING ONLY, ${inventoryPurchaseCount} receipts)</strong></td>
        <td class="numeric"><strong>₱${inventoryPurchasesSubtotal.toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</strong></td>
      `;
      tfoot.appendChild(inventorySubtotalRow);
    }
    tableClone.appendChild(tfoot);
  }

  if (window.KatungganPlainPrint) {
    window.KatungganPlainPrint({
      title: 'EXPENSES & COST OF SERVICES REPORT',
      subtitle: 'Operating Expenses (OPEX), Cost of Services (COS), and Inventory Purchases (monitoring only)',
      period: periodText,
      orientation: 'landscape',
      tableHtml: tableClone.outerHTML
    });
  }
 });

 document.getElementById('expenseExport')?.addEventListener('click', () => {
  const printTable = document.querySelector('.expenses-report-preview table');
  if (!printTable) return;
  const periodText = document.querySelector('.expense-report-period')?.textContent || document.querySelector('#expenseReportsModal .modal-body > p')?.textContent || 'All dates';
  const safePeriod = periodText.replace(/[^a-zA-Z0-9_-]+/g, '_');

  const headers = ['Expense Date', 'Voucher Date', 'Classification', 'Category', 'Payee / Vendor', 'Description / Purpose', 'Payment Method / Status', 'Amount (PHP)'];
  function escapeCsv(val, isNum) {
    if (isNum) {
      const num = Number(String(val || '0').replace(/[^0-9.-]+/g, ''));
      return isNaN(num) ? '0.00' : num.toFixed(2);
    }
    let text = String(val || '').trim();
    if (/^[=+\-@\t\r]/.test(text)) text = "'" + text;
    return '"' + text.replace(/"/g, '""') + '"';
  }

  const csvLines = [];
  csvLines.push(['Katunggan Cove Resort - Expenses & Cost of Services Report'].map(v => '"' + v + '"').join(','));
  csvLines.push(['Reporting Period: ' + periodText].map(v => '"' + v + '"').join(','));
  csvLines.push(['Generated: ' + new Date().toLocaleString('en-US', { month: '2-digit', day: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' }).replaceAll('/', '-')].map(v => '"' + v + '"').join(','));
  csvLines.push([]);
  csvLines.push(headers.map(h => '"' + h + '"').join(','));

  const rows = printTable.querySelectorAll('tbody tr:not(:has(.empty-state))');
  let totalDisbursements = 0;
  let inventoryPurchasesSubtotal = 0;
  let inventoryPurchaseCount = 0;

  rows.forEach(r => {
    const cells = [...r.querySelectorAll('td')];
    if (cells.length >= 8) {
      const rawAmt = Number(cells[7].textContent.replace(/[^0-9.-]+/g, '')) || 0;
      if (r.dataset.sourceType === 'inventory_purchase') {
        inventoryPurchasesSubtotal += rawAmt;
        inventoryPurchaseCount++;
      } else {
        totalDisbursements += rawAmt;
      }

      const line = [
        escapeCsv(cells[0].textContent, false),
        escapeCsv(cells[1].textContent, false),
        escapeCsv(cells[2].textContent, false),
        escapeCsv(cells[3].textContent, false),
        escapeCsv(cells[4].textContent, false),
        escapeCsv(cells[5].textContent, false),
        escapeCsv(cells[6].textContent, false),
        escapeCsv(rawAmt, true)
      ];
      csvLines.push(line.join(','));
    }
  });

  csvLines.push([]);
  csvLines.push(['TOTAL RECORDED DISBURSEMENTS', '', '', '', '', '', '', totalDisbursements.toFixed(2)].map((v, i) => i === 7 ? v : (v ? '"' + v + '"' : '')).join(','));
  if (inventoryPurchaseCount > 0) {
    csvLines.push(['INVENTORY PURCHASES SUBTOTAL (MONITORING ONLY)', '', '', '', '', '', '', inventoryPurchasesSubtotal.toFixed(2)].map((v, i) => i === 7 ? v : (v ? '"' + v + '"' : '')).join(','));
  }

  const content = '\uFEFF' + csvLines.join('\r\n');
  const url = URL.createObjectURL(new Blob([content], { type: 'text/csv;charset=utf-8;' }));
  const a = document.createElement('a');
  a.href = url;
  a.download = `Katunggan_Expenses_${safePeriod}.csv`;
  document.body.appendChild(a);
  a.click();
  a.remove();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
 });
});
