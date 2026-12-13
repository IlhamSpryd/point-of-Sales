# Log verifikasi audit

Log mentah, perintah, dan kode keluar disimpan di luar repo:

```text
/home/ilhamspryd/.local/state/apeiron-chart-audit/checkpoint.EcgtLN/evidence/
```

Di pengelola file Linux, tekan `Ctrl+L`, tempel path di atas, lalu tekan `Enter`. Folder `.local` tersembunyi dalam tampilan biasa.

| Bukti | Nama file di folder log |
|---|---|
| PHPUnit | `arch-unit-final.log`, `reports-finance-final.log`, `sales-inventory-final.log`, `export-plan-security-final.log` |
| PHPStan, Pint, dan Git | `phpstan-final.log`, `pint-final-delta.log`, `pint-final-global.log`, `git-diff-final.log` |
| Browser | `browser-final.log`, `browser-ordering.log`, `import-green.log` |
| Skema dan performa | `schema-upgrade-data.log`, `perf-before.json`, `perf-final.json` |

Kembali ke [laporan akhir](../REPORT.md) atau [matriks acceptance](../matrix.md).
