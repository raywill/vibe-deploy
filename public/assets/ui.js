'use strict';
document.addEventListener('click', async (event) => {
  const button = event.target.closest('.copy-button');
  if (button) {
    const field = button.closest('.copy').querySelector('textarea');
    try { await navigator.clipboard.writeText(field.value); button.textContent='已复制'; }
    catch { field.focus(); field.select(); button.textContent='请手动复制'; }
  }
});
document.addEventListener('submit', (event) => {
  const prompt=event.submitter?.dataset.confirm;
  if (prompt && !window.confirm(prompt)) event.preventDefault();
});
