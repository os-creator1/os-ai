{{-- Only var(--color-*) runtime tokens, so Light, Dark and Mocha apply unchanged. --}}
<style>
    .bi { display: flex; flex-direction: column; gap: 1rem; }
    .bi-panel { background: var(--color-surface, #fff); border: 1px solid var(--color-border, #E5E1DA); border-radius: .75rem; padding: 1.25rem; color: var(--color-text-primary, #262522); }
    .bi-title { font-size: 1.5rem; font-weight: 600; margin: 0; color: var(--color-text-primary, #262522); }
    .bi-h { font-size: .75rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--color-text-muted, #6F6D67); margin: 0 0 .75rem; }
    .bi-muted { color: var(--color-text-muted, #6F6D67); font-size: .8125rem; }
    .bi-lines { list-style: none; padding: 0; margin: .5rem 0 0; }
    .bi-lines li { padding: .2rem 0; }
    .bi-item { border-top: 1px solid var(--color-border, #E5E1DA); padding: .9rem 0; }
    .bi-item:first-of-type { border-top: 0; padding-top: 0; }
    .bi-item h3 { font-size: 1rem; font-weight: 600; margin: 0 0 .25rem; color: var(--color-text-primary, #262522); overflow-wrap: anywhere; }
    .bi-tags { display: flex; flex-wrap: wrap; gap: .35rem 1rem; margin: .35rem 0; }
    .bi-actions { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; margin-top: .5rem; }
    .bi-actions form { display: inline-flex; gap: .35rem; margin: 0; }
    .bi-actions select { width: auto; padding-right: 2.25rem; }
    .bi-tabs { display: flex; flex-wrap: wrap; gap: 1rem; margin-bottom: .75rem; }
    .bi-tabs a { color: var(--color-text-muted, #6F6D67); border-bottom: 2px solid transparent; text-decoration: none; }
    .bi-tabs a.is-active { color: var(--color-primary, #B5524C); border-bottom-color: var(--color-primary, #B5524C); }
    .bi-table-wrap { overflow-x: auto; }
    .bi-table { width: 100%; font-size: .875rem; margin-bottom: 1rem; }
    .bi-table th, .bi-table td { padding: .4rem .5rem; border-bottom: 1px solid var(--color-border, #E5E1DA); text-align: right; }
    .bi-table th:first-child, .bi-table td:first-child { text-align: left; }
    .bi-plan-item { border-top: 1px solid var(--color-border, #E5E1DA); padding: .75rem 0; overflow-wrap: anywhere; }
    .bi-plan-head { display: flex; gap: .5rem; align-items: center; }
    .bi-plan-action { margin-top: .5rem; display: flex; flex-direction: column; gap: .25rem; align-items: flex-start; }
    .bi-plan-action label, .bi-plan-action .form-control { width: 100%; }
    .bi-plan-action .bi-proposal { width: 100%; }
    .bi-proposal { border: 1px solid var(--color-border, #E5E1DA); border-radius: .5rem; padding: .75rem; margin-top: .5rem; overflow-wrap: anywhere; white-space: pre-line; }
    .bi-search { width: auto; max-width: 100%; }
    .bi a.btn[aria-current="page"] { border-color: var(--color-primary, #B5524C); color: var(--color-primary, #B5524C); font-weight: 600; }
    .bi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: .25rem 1rem; }
</style>
