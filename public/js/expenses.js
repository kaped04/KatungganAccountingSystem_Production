document.addEventListener('DOMContentLoaded',function(){
 const open=m=>{if(m){m.classList.add('show');m.setAttribute('aria-hidden','false')}};
 const close=m=>{if(m){m.classList.remove('show');m.setAttribute('aria-hidden','true')}};
 document.querySelectorAll('[data-open-modal]').forEach(b=>b.addEventListener('click',()=>open(document.getElementById(b.dataset.openModal))));
 document.querySelectorAll('[data-close-modal]').forEach(b=>b.addEventListener('click',()=>close(b.closest('.modal'))));
 document.querySelectorAll('.modal').forEach(m=>m.addEventListener('click',e=>{if(e.target===m)close(m)}));
 document.addEventListener('keydown',e=>{if(e.key==='Escape')document.querySelectorAll('.modal.show').forEach(close)});
 const classSelect=document.getElementById('expenseClassification'), category=document.getElementById('expenseCategory');
 const expenseDate=document.getElementById('expenseDate');
 const paymentMethod=document.getElementById('paymentMethod');
 const referenceNumber=document.querySelector('#recordExpenseForm [name="reference_number"]');
 const checkFields=['bankNameLabel','bankAccountLabel','checkNumberLabel'].map(id=>document.getElementById(id));
 function updateVoucherFields(){
  if(!paymentMethod)return;
  const type=paymentMethod.value;
  const isVoucher=type==='Cash Voucher'||type==='Check Voucher';
  if(expenseDate){
   expenseDate.readOnly=false;
  }
  if(classSelect)classSelect.disabled=false;
  if(category)category.disabled=false;
  if(referenceNumber){
   referenceNumber.readOnly=isVoucher;
   referenceNumber.placeholder=isVoucher?'Auto-generated for this voucher':'Optional reference';
   if(isVoucher)referenceNumber.value='';
  }
  checkFields.forEach(label=>{
   if(!label)return;
   label.style.display=type==='Check Voucher'?'block':'none';
  });
  if(type==='Check Voucher'){
   document.querySelector('[name="bank_name"]')?.setAttribute('required','required');
   document.querySelector('[name="bank_account_number"]')?.setAttribute('required','required');
   document.querySelector('[name="check_number"]')?.setAttribute('required','required');
  }else{
   ['bank_name','bank_account_number','check_number'].forEach(name=>{
    document.querySelector(`[name="${name}"]`)?.removeAttribute('required');
   });
  }
 }
  paymentMethod?.addEventListener('change',updateVoucherFields);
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
 classSelect?.addEventListener('change',()=>{category.replaceChildren(new Option('Choose a category',''));(window.expenseCategories[classSelect.value]||[]).forEach(c=>category.add(new Option(c,c)));checkOthersCategory();});
 const filterForm=document.querySelector('.expenses-filters');
 const categoryFilter=filterForm?.elements.category;
 const refreshFilterCategories=()=>{if(!categoryFilter)return;const prior=categoryFilter.value;const cls=filterForm.elements.classification.value;const allowed=cls==='All'?Object.values(window.expenseCategories).flat():(window.expenseCategories[cls]||[]);categoryFilter.replaceChildren(new Option('All','All'));allowed.forEach(c=>categoryFilter.add(new Option(c,c)));categoryFilter.value=allowed.includes(prior)?prior:'All';};
 filterForm?.elements.classification.addEventListener('change',refreshFilterCategories);
 refreshFilterCategories();
 filterForm?.addEventListener('submit',e=>{const start=filterForm.elements.from.value,end=filterForm.elements.to.value;if(start&&end&&end<start){e.preventDefault();filterForm.elements.to.setCustomValidity('End date must be on or after the start date.');filterForm.elements.to.reportValidity();}else filterForm.elements.to.setCustomValidity('');});
 filterForm?.elements.to.addEventListener('input',function(){this.setCustomValidity('')});
 document.querySelectorAll('[data-void-expense]').forEach(b=>b.addEventListener('click',()=>{document.getElementById('voidExpenseId').value=b.dataset.voidExpense;document.getElementById('voidExpenseLabel').textContent=b.dataset.expenseLabel;open(document.getElementById('voidExpenseModal'))}));
 document.querySelectorAll('.password-toggle-btn').forEach(btn=>{btn.addEventListener('click',function(){const wrap=this.closest('.password-field-wrapper');if(!wrap)return;const inp=wrap.querySelector('input');if(!inp)return;const isPass=inp.type==='password';inp.type=isPass?'text':'password';const show=this.querySelector('.eye-show'),hide=this.querySelector('.eye-hide');if(show&&hide){show.style.display=isPass?'none':'block';hide.style.display=isPass?'block':'none';}});});
 ['recordExpenseForm','voidExpenseForm'].forEach(id=>document.getElementById(id)?.addEventListener('submit',function(e){if(e.defaultPrevented)return;const btn=this.querySelector('button[type=submit]');if(btn){btn.disabled=true;btn.textContent='Saving…'}}));

 // -------------------------------------------------------------
 // Plain Report Print & Clean CSV Export (Only 2 buttons)
 // -------------------------------------------------------------
 document.getElementById('expensePrint')?.addEventListener('click', () => {
  const printTable = document.querySelector('.expenses-report-preview table');
  if (!printTable) return;
  const periodText = document.querySelector('.expense-report-period')?.textContent || document.querySelector('#expenseReportsModal .modal-body > p')?.textContent || 'All dates';

  // Compute table total if not already present
  const tableClone = printTable.cloneNode(true);
  const rows = tableClone.querySelectorAll('tbody tr:not(:has(.empty-state))');
  let totalDisbursements = 0;
  rows.forEach(r => {
    const amtCell = r.querySelector('td.numeric');
    if (amtCell) {
      const val = Number(amtCell.textContent.replace(/[^0-9.-]+/g, '')) || 0;
      totalDisbursements += val;
    }
  });

  if (rows.length && !tableClone.querySelector('tfoot')) {
    const tfoot = document.createElement('tfoot');
    tfoot.innerHTML = `
      <tr class="total-row">
        <td colspan="6"><strong>TOTAL RECORDED DISBURSEMENTS (${rows.length} records)</strong></td>
        <td class="numeric"><strong>₱${totalDisbursements.toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</strong></td>
      </tr>
    `;
    tableClone.appendChild(tfoot);
  }

  if (window.KatungganPlainPrint) {
    window.KatungganPlainPrint({
      title: 'EXPENSES & COST OF SERVICES REPORT',
      subtitle: 'Operating Expenses (OPEX) & Direct Cost of Services (COS) Disbursements',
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

  const headers = ['Date', 'Classification', 'Category', 'Payee / Vendor', 'Description / Purpose', 'Payment Method', 'Amount (PHP)'];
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

  rows.forEach(r => {
    const cells = [...r.querySelectorAll('td')];
    if (cells.length >= 7) {
      const rawAmt = Number(cells[6].textContent.replace(/[^0-9.-]+/g, '')) || 0;
      totalDisbursements += rawAmt;

      const line = [
        escapeCsv(cells[0].textContent, false),
        escapeCsv(cells[1].textContent, false),
        escapeCsv(cells[2].textContent, false),
        escapeCsv(cells[3].textContent, false),
        escapeCsv(cells[4].textContent, false),
        escapeCsv(cells[5].textContent, false),
        escapeCsv(rawAmt, true)
      ];
      csvLines.push(line.join(','));
    }
  });

  csvLines.push([]);
  csvLines.push(['TOTAL RECORDED DISBURSEMENTS', '', '', '', '', '', totalDisbursements.toFixed(2)].map((v, i) => i === 6 ? v : (v ? '"' + v + '"' : '')).join(','));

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
