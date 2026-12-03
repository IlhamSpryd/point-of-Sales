/**
 * Apeiron POS — Multi-Tenant Partitioned Offline Queue & IndexedDB Manager (DEC-001 / DEC-006 / TR-003)
 * Menangani antrean transaksi lokal terisolasi per tenant_id, status luring peramban, dan sinkronisasi idempoten otomatis.
 */
(function (window) {
    'use strict';

    const DB_VERSION = 1;
    const STORE_NAME = 'offline_orders';
    const SYNC_CHUNK_SIZE = 5;
    const MAX_TRANSIENT_RETRIES = 3;
    const BASE_BACKOFF_MS = 400;
    const MAX_BACKOFF_MS = 5000;

    let dbPromise = null;
    let currentDb = null;
    let currentTenantId = null;
    let currentUserId = null;
    let cachedPendingCount = 0;
    let cachedFailedCount = 0;
    let syncPromise = null;

    function getActiveTenantId() {
        const metaTenant = document.querySelector('meta[name="tenant-id"]')?.getAttribute('content');
        return metaTenant || window.__APEIRON_BOOT__?.tenantId || window.ApeironTenantId || null;
    }

    function getActiveUserId() {
        const metaUser = document.querySelector('meta[name="user-id"]')?.getAttribute('content');
        return metaUser || window.__APEIRON_BOOT__?.userId || window.ApeironUserId || '0';
    }

    function getTenantCountKey(tenantId) {
        return `apeiron_pos_pending_count_${tenantId}`;
    }

    function getScopedCountKey(tenantId, userId) {
        return `apeiron_pos_pending_count_${tenantId}_${userId || '0'}`;
    }

    function getScopedFailedCountKey(tenantId, userId) {
        return `apeiron_pos_failed_count_${tenantId}_${userId || '0'}`;
    }

    function readStoredPendingCount() {
        const tenantId = getActiveTenantId();
        if (!tenantId) {
            return 0;
        }
        const scopedRaw = localStorage.getItem(getScopedCountKey(tenantId, getActiveUserId()));
        if (scopedRaw !== null) {
            return Math.max(0, parseInt(scopedRaw, 10) || 0);
        }
        return Math.max(0, parseInt(localStorage.getItem(getTenantCountKey(tenantId)) || '0', 10) || 0);
    }

    function readStoredFailedCount() {
        const tenantId = getActiveTenantId();
        if (!tenantId) {
            return 0;
        }
        return Math.max(0, parseInt(localStorage.getItem(getScopedFailedCountKey(tenantId, getActiveUserId())) || '0', 10) || 0);
    }

    function syncCountState(count, tenantId = null, userId = null, failedCount = null) {
        const resolvedTenant = tenantId || getActiveTenantId();
        const resolvedUser = userId || getActiveUserId();
        const normalized = Math.max(0, parseInt(String(count ?? 0), 10) || 0);
        const normalizedFailed = failedCount === null || failedCount === undefined
            ? cachedFailedCount
            : Math.max(0, parseInt(String(failedCount), 10) || 0);
        cachedPendingCount = normalized;
        cachedFailedCount = normalizedFailed;
        if (resolvedTenant) {
            try {
                localStorage.setItem(getTenantCountKey(resolvedTenant), String(normalized));
                localStorage.setItem(getScopedCountKey(resolvedTenant, resolvedUser), String(normalized));
                localStorage.setItem(getScopedFailedCountKey(resolvedTenant, resolvedUser), String(normalizedFailed));
            } catch (e) {
                console.warn('[OFFLINE POS] Gagal menyimpan cached pending count:', e);
            }
        }
        window.dispatchEvent(new CustomEvent('offline-queue-updated', {
            detail: {
                count: normalized,
                pendingCount: normalized,
                failedCount: normalizedFailed,
            }
        }));
    }

    cachedPendingCount = readStoredPendingCount();
    cachedFailedCount = readStoredFailedCount();

    function getDbName(tenantId, userId) {
        if (!tenantId) {
            throw new Error('[OFFLINE POS] Konteks tenant_id tidak ditemukan. Akses IndexedDB dibatalkan demi keamanan multi-tenant.');
        }
        return `apeiron_pos_tenant_${tenantId}_user_${userId || '0'}`;
    }

    function closeDatabase() {
        if (currentDb) {
            try {
                currentDb.close();
            } catch (e) {
                console.warn('[OFFLINE POS] Gagal menutup koneksi IndexedDB:', e);
            }
            currentDb = null;
        }
        dbPromise = null;
        currentTenantId = null;
        currentUserId = null;
    }

    function openDatabase() {
        const tenantId = getActiveTenantId();
        const userId = getActiveUserId();
        if (!tenantId) {
            const err = new Error('[OFFLINE POS] Konteks tenant_id tidak ditemukan. Akses IndexedDB ditolak demi isolasi multi-tenant (DEC-001).');
            console.error(err.message);
            return Promise.reject(err);
        }

        // Jika tenant atau user beralih pada terminal tablet bersama, tutup database sebelumnya
        if ((currentTenantId && String(currentTenantId) !== String(tenantId)) ||
            (currentUserId && String(currentUserId) !== String(userId))) {
            closeDatabase();
        }

        if (dbPromise && currentDb && String(currentTenantId) === String(tenantId) && String(currentUserId) === String(userId)) {
            return dbPromise;
        }

        currentTenantId = tenantId;
        currentUserId = userId;
        const dbName = getDbName(tenantId, userId);

        dbPromise = new Promise((resolve, reject) => {
            const request = window.indexedDB.open(dbName, DB_VERSION);

            request.onupgradeneeded = (event) => {
                const db = event.target.result;
                if (!db.objectStoreNames.contains(STORE_NAME)) {
                    const store = db.createObjectStore(STORE_NAME, { keyPath: 'offline_client_uuid' });
                    store.createIndex('created_at', 'created_at', { unique: false });
                    store.createIndex('sync_status', 'sync_status', { unique: false });
                    store.createIndex('tenant_id', 'tenant_id', { unique: false });
                }
            };

            request.onsuccess = (event) => {
                currentDb = event.target.result;
                resolve(currentDb);
            };

            request.onerror = (event) => {
                console.error(`[OFFLINE POS] Gagal membuka IndexedDB [${dbName}]:`, event.target.error);
                dbPromise = null;
                currentDb = null;
                reject(event.target.error);
            };
        });

        return dbPromise;
    }

    function sleepWithJitter(attempt) {
        const exp = Math.min(MAX_BACKOFF_MS, BASE_BACKOFF_MS * Math.pow(2, attempt));
        const jitter = Math.floor(Math.random() * 250);
        return new Promise((resolve) => setTimeout(resolve, exp + jitter));
    }

    function notifyServiceWorkerPurge() {
        try {
            if (!('serviceWorker' in navigator)) return;
            const msg = { type: 'APEIRON_PURGE_AUTH_CACHES' };
            if (navigator.serviceWorker.controller) {
                navigator.serviceWorker.controller.postMessage(msg);
            }
            if (navigator.serviceWorker.ready) {
                navigator.serviceWorker.ready.then((reg) => {
                    if (reg && reg.active) {
                        reg.active.postMessage(msg);
                    }
                }).catch(() => {});
            }
        } catch (e) {
            console.warn('[OFFLINE POS] Gagal mengirim sinyal purge SW:', e);
        }
    }

    function clearScopedStorage(tenantId, activeUser) {
        if (!tenantId) return;
        try {
            localStorage.removeItem(getTenantCountKey(tenantId));
            localStorage.removeItem(getScopedCountKey(tenantId, activeUser));
            localStorage.removeItem(getScopedFailedCountKey(tenantId, activeUser));
        } catch (e) {
            console.warn('[OFFLINE POS] Gagal membersihkan localStorage offline queue:', e);
        }
    }

    class NonRetryableSyncError extends Error {
        constructor(message, statusCode) {
            super(message);
            this.name = 'NonRetryableSyncError';
            this.statusCode = statusCode;
        }
    }

    class AuthSyncError extends Error {
        constructor(message, statusCode) {
            super(message);
            this.name = 'AuthSyncError';
            this.statusCode = statusCode;
        }
    }

    const ApeironOfflinePos = {
        isOnline: navigator.onLine,

        getTenantId() {
            return getActiveTenantId();
        },

        closeDatabase() {
            closeDatabase();
        },

        async purgeDatabase(targetTenantId = null, targetUserId = null) {
            const tenantId = targetTenantId || currentTenantId || getActiveTenantId();
            const activeUser = targetUserId || currentUserId || getActiveUserId();
            closeDatabase();
            cachedPendingCount = 0;
            cachedFailedCount = 0;
            clearScopedStorage(tenantId, activeUser);
            notifyServiceWorkerPurge();

            window.dispatchEvent(new CustomEvent('offline-queue-updated', {
                detail: { count: 0, pendingCount: 0, failedCount: 0 }
            }));

            if (!tenantId || !window.indexedDB) {
                return false;
            }

            const dbName = getDbName(tenantId, activeUser);
            return await new Promise((resolve) => {
                let done = false;
                const finish = (ok) => {
                    if (!done) {
                        done = true;
                        resolve(ok);
                    }
                };
                const guardTimer = setTimeout(() => finish(false), 350);
                try {
                    const req = window.indexedDB.deleteDatabase(dbName);
                    req.onsuccess = () => {
                        clearTimeout(guardTimer);
                        finish(true);
                    };
                    req.onerror = () => {
                        clearTimeout(guardTimer);
                        finish(false);
                    };
                    req.onblocked = () => {
                        clearTimeout(guardTimer);
                        finish(false);
                    };
                } catch (err) {
                    clearTimeout(guardTimer);
                    console.warn('[OFFLINE POS] Gagal menghapus IndexedDB saat logout:', err);
                    finish(false);
                }
            });
        },

        generateUuid() {
            return 'OFFLINE-' + 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
                const r = Math.random() * 16 | 0;
                const v = c === 'x' ? r : (r & 0x3 | 0x8);
                return v.toString(16);
            });
        },

        getCachedPendingCount() {
            return Math.max(cachedPendingCount, readStoredPendingCount());
        },

        getCachedFailedCount() {
            return Math.max(cachedFailedCount, readStoredFailedCount());
        },

        async enqueueOrder(orderPayload) {
            const tenantId = getActiveTenantId();
            if (!tenantId) {
                throw new Error('[OFFLINE POS] Konteks tenant aktif tidak tersedia. Transaksi offline ditolak.');
            }

            // DEC-006: Batasan transaksi offline hanya boleh metode CASH
            const method = (orderPayload.payment_method || 'cash').toLowerCase();
            if (method !== 'cash') {
                throw new Error('Transaksi luring (offline) hanya mendukung metode pembayaran TUNAI (CASH).');
            }

            const db = await openDatabase();
            const plainInput = JSON.parse(JSON.stringify(orderPayload || {}));
            const uuid = plainInput.offline_client_uuid || this.generateUuid();
            const userId = getActiveUserId();
            const parsedUserId = parseInt(userId, 10) || null;
            const parsedShiftId = window.__APEIRON_BOOT__?.shiftId || window.ApeironShiftId || null;

            const record = {
                offline_client_uuid: uuid,
                tenant_id: String(tenantId),
                offline_created_by_user_id: parsedUserId,
                offline_shift_id: parsedShiftId ? parseInt(parsedShiftId, 10) : null,
                idempotency_key: plainInput.idempotency_key || ('offline-sync-' + uuid),
                payment_method: 'cash',
                payload: {
                    ...plainInput,
                    offline_client_uuid: uuid,
                    offline_created_by_user_id: parsedUserId,
                    offline_shift_id: parsedShiftId ? parseInt(parsedShiftId, 10) : null,
                    payment_method: 'cash',
                    tenant_id: String(tenantId)
                },
                sync_status: 'pending',
                retry_count: 0,
                last_error: null,
                failed_at: null,
                created_at: new Date().toISOString()
            };

            return new Promise((resolve, reject) => {
                let settled = false;
                const fail = (err) => {
                    if (!settled) {
                        settled = true;
                        reject(err instanceof Error ? err : new Error(String(err || 'IndexedDB write failed.')));
                    }
                };

                const tx = db.transaction(STORE_NAME, 'readwrite');
                const store = tx.objectStore(STORE_NAME);
                const req = store.put(record);

                // F-01: Resolve strictly on tx.oncomplete (authoritative IndexedDB disk commit), never req.onsuccess.
                tx.oncomplete = () => {
                    if (!settled) {
                        settled = true;
                        console.log(`[OFFLINE POS] Order berhasil disimpan di antrean lokal tenant [${tenantId}] - [${uuid}]`);
                        this.notifyQueueChanged().catch(() => {});
                        resolve(record);
                    }
                };
                tx.onabort = () => fail(tx.error || new Error('IndexedDB transaction aborted before commit.'));
                tx.onerror = (e) => fail(e?.target?.error || tx.error || new Error('IndexedDB transaction failed.'));
                req.onerror = (e) => fail(e?.target?.error || tx.error || new Error('IndexedDB put request failed.'));
            });
        },

        async getAllOrdersForActiveTenant() {
            const tenantId = getActiveTenantId();
            if (!tenantId) {
                return [];
            }

            const db = await openDatabase();
            return new Promise((resolve, reject) => {
                const tx = db.transaction(STORE_NAME, 'readonly');
                const store = tx.objectStore(STORE_NAME);
                const req = store.getAll();

                req.onsuccess = () => {
                    const rows = (req.result || [])
                        .filter(p => p.tenant_id && String(p.tenant_id) === String(tenantId));
                    resolve(rows);
                };

                req.onerror = (e) => reject(e.target.error);
            });
        },

        async getPendingOrders() {
            const rows = await this.getAllOrdersForActiveTenant();
            return rows.filter(r => r.sync_status === 'pending');
        },

        async getFailedOrders() {
            const rows = await this.getAllOrdersForActiveTenant();
            return rows.filter(r => r.sync_status === 'failed');
        },

        async getPendingCount() {
            const pending = await this.getPendingOrders();
            return pending.length;
        },

        async getFailedCount() {
            const failed = await this.getFailedOrders();
            return failed.length;
        },

        async removeOrder(uuid) {
            const db = await openDatabase();
            return new Promise((resolve, reject) => {
                let settled = false;
                const fail = (err) => {
                    if (!settled) {
                        settled = true;
                        reject(err instanceof Error ? err : new Error(String(err || 'IndexedDB delete failed.')));
                    }
                };

                const tx = db.transaction(STORE_NAME, 'readwrite');
                const store = tx.objectStore(STORE_NAME);
                const req = store.delete(uuid);

                tx.oncomplete = () => {
                    if (!settled) {
                        settled = true;
                        this.notifyQueueChanged().catch(() => {});
                        resolve();
                    }
                };
                tx.onabort = () => fail(tx.error || new Error('IndexedDB delete aborted.'));
                tx.onerror = (e) => fail(e?.target?.error || tx.error || new Error('IndexedDB delete transaction failed.'));
                req.onerror = (e) => fail(e?.target?.error || tx.error || new Error('IndexedDB delete request failed.'));
            });
        },

        async markOrderFailed(uuid, errorMessage) {
            if (!uuid) return;
            const db = await openDatabase();
            return new Promise((resolve, reject) => {
                let settled = false;
                const fail = (err) => {
                    if (!settled) {
                        settled = true;
                        reject(err instanceof Error ? err : new Error(String(err || 'IndexedDB quarantine update failed.')));
                    }
                };

                const tx = db.transaction(STORE_NAME, 'readwrite');
                const store = tx.objectStore(STORE_NAME);
                const getReq = store.get(uuid);

                getReq.onsuccess = () => {
                    const existing = getReq.result;
                    if (!existing) return;
                    const updated = {
                        ...existing,
                        sync_status: 'failed',
                        retry_count: (parseInt(existing.retry_count || 0, 10) || 0) + 1,
                        last_error: String(errorMessage || 'Order rejected by server during sync.').slice(0, 500),
                        failed_at: new Date().toISOString(),
                    };
                    const putReq = store.put(updated);
                    putReq.onerror = (e) => fail(e?.target?.error || tx.error);
                };
                getReq.onerror = (e) => fail(e?.target?.error || tx.error);

                tx.oncomplete = () => {
                    if (!settled) {
                        settled = true;
                        this.notifyQueueChanged().catch(() => {});
                        resolve();
                    }
                };
                tx.onabort = () => fail(tx.error || new Error('IndexedDB quarantine aborted.'));
                tx.onerror = (e) => fail(e?.target?.error || tx.error);
            });
        },

        async requeueFailedOrder(uuid) {
            if (!uuid) return;
            const db = await openDatabase();
            await new Promise((resolve, reject) => {
                let settled = false;
                const fail = (err) => {
                    if (!settled) {
                        settled = true;
                        reject(err instanceof Error ? err : new Error(String(err || 'IndexedDB requeue failed.')));
                    }
                };
                const tx = db.transaction(STORE_NAME, 'readwrite');
                const store = tx.objectStore(STORE_NAME);
                const getReq = store.get(uuid);

                getReq.onsuccess = () => {
                    const existing = getReq.result;
                    if (!existing) return;
                    const updated = {
                        ...existing,
                        sync_status: 'pending',
                        last_error: null,
                        failed_at: null,
                    };
                    const putReq = store.put(updated);
                    putReq.onerror = (e) => fail(e?.target?.error || tx.error);
                };
                getReq.onerror = (e) => fail(e?.target?.error || tx.error);

                tx.oncomplete = () => {
                    if (!settled) {
                        settled = true;
                        resolve();
                    }
                };
                tx.onabort = () => fail(tx.error || new Error('IndexedDB requeue aborted.'));
                tx.onerror = (e) => fail(e?.target?.error || tx.error);
            });
            await this.notifyQueueChanged();
        },

        async retryFailedOrders(uuid = null) {
            if (uuid) {
                await this.requeueFailedOrder(uuid);
            } else {
                const failed = await this.getFailedOrders();
                for (const record of failed) {
                    await this.requeueFailedOrder(record.offline_client_uuid);
                }
            }
            return this.syncPendingOrders();
        },

        async _sendSyncBatchWithRetry(ordersPayload, tenantId, csrfToken) {
            let lastError = null;
            for (let attempt = 0; attempt <= MAX_TRANSIENT_RETRIES; attempt++) {
                if (!navigator.onLine) {
                    throw new Error('Device went offline during sync.');
                }

                try {
                    const response = await fetch('/pos/offline/sync', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken || ''
                        },
                        body: JSON.stringify({ orders: ordersPayload, tenant_id: tenantId })
                    });

                    if (response.status === 401 || response.status === 419) {
                        throw new AuthSyncError(`Authentication required (HTTP ${response.status}).`, response.status);
                    }

                    if (response.status >= 400 && response.status < 500 && response.status !== 429) {
                        let msg = `Validation error (HTTP ${response.status})`;
                        try {
                            const errJson = await response.json();
                            msg = errJson?.message || msg;
                        } catch (_) {}
                        throw new NonRetryableSyncError(msg, response.status);
                    }

                    if (!response.ok) {
                        throw new Error(`HTTP error ${response.status}: ${response.statusText}`);
                    }

                    return await response.json();
                } catch (err) {
                    if (err instanceof NonRetryableSyncError || err instanceof AuthSyncError) {
                        throw err;
                    }
                    lastError = err;
                    if (attempt < MAX_TRANSIENT_RETRIES && navigator.onLine) {
                        await sleepWithJitter(attempt);
                        continue;
                    }
                    throw lastError;
                }
            }
            throw lastError;
        },

        async _applySyncResults(results) {
            let syncedCount = 0;
            let failedCount = 0;
            for (const res of (results || [])) {
                const uuid = res?.offline_client_uuid;
                if (!uuid) continue;
                if (res.status === 'synced' || res.status === 'already_synced' || res.status === 'duplicate_skipped' || res.sync_status === 'duplicate_skipped') {
                    await this.removeOrder(uuid);
                    syncedCount++;
                } else if (res.status === 'rejected' || res.status === 'failed' || res.sync_status === 'failed' || res.failed === true) {
                    await this.markOrderFailed(uuid, res.error || 'Order rejected by server.');
                    failedCount++;
                }
            }
            return { syncedCount, failedCount };
        },

        async syncPendingOrders() {
            if (syncPromise) {
                return syncPromise;
            }

            const run = (async () => {
                const tenantId = getActiveTenantId();
                if (!tenantId) {
                    console.warn('[OFFLINE POS] Sinkronisasi ditolak: konteks tenant aktif tidak tersedia.');
                    return { synced: 0, pending: 0, failed: 0, error: 'missing_tenant_context' };
                }

                if (!navigator.onLine) {
                    console.warn('[OFFLINE POS] Sinkronisasi ditunda: perangkat masih dalam kondisi offline.');
                    return { synced: 0, pending: await this.getPendingCount(), failed: await this.getFailedCount() };
                }

                const pending = await this.getPendingOrders();
                const failedCurrent = await this.getFailedCount();
                if (pending.length === 0) {
                    syncCountState(0, tenantId, null, failedCurrent);
                    return { synced: 0, pending: 0, failed: failedCurrent };
                }

                // Validasi fail-closed: pastikan semua payload terverifikasi milik tenant aktif (DEC-001)
                const validRecords = pending.filter(p => p.tenant_id && String(p.tenant_id) === String(tenantId));
                if (validRecords.length === 0) {
                    return { synced: 0, pending: 0, failed: failedCurrent };
                }

                console.log(`[OFFLINE POS] Memulai sinkronisasi ${validRecords.length} transaksi offline tenant [${tenantId}] dalam chunk <= ${SYNC_CHUNK_SIZE}...`);
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

                let totalSynced = 0;
                let totalFailed = 0;
                const allResults = [];

                try {
                    for (let i = 0; i < validRecords.length; i += SYNC_CHUNK_SIZE) {
                        const chunk = validRecords.slice(i, i + SYNC_CHUNK_SIZE);
                        const chunkPayloads = chunk.map(r => r.payload);

                        try {
                            const data = await this._sendSyncBatchWithRetry(chunkPayloads, tenantId, csrfToken);
                            const results = data.data?.results || [];
                            allResults.push(...results);
                            const outcome = await this._applySyncResults(results);
                            totalSynced += outcome.syncedCount;
                            totalFailed += outcome.failedCount;
                        } catch (chunkErr) {
                            if (chunkErr instanceof NonRetryableSyncError) {
                                if (chunk.length > 1) {
                                    // Poison-pill isolation: fallback to per-item sync so valid records succeed
                                    for (const singleRecord of chunk) {
                                        try {
                                            const singleData = await this._sendSyncBatchWithRetry([singleRecord.payload], tenantId, csrfToken);
                                            const singleResults = singleData.data?.results || [];
                                            allResults.push(...singleResults);
                                            const outcome = await this._applySyncResults(singleResults);
                                            totalSynced += outcome.syncedCount;
                                            totalFailed += outcome.failedCount;
                                        } catch (singleErr) {
                                            if (singleErr instanceof NonRetryableSyncError) {
                                                await this.markOrderFailed(singleRecord.offline_client_uuid, singleErr.message);
                                                totalFailed++;
                                                allResults.push({
                                                    offline_client_uuid: singleRecord.offline_client_uuid,
                                                    status: 'rejected',
                                                    sync_status: 'failed',
                                                    failed: true,
                                                    error: singleErr.message,
                                                });
                                            } else {
                                                throw singleErr;
                                            }
                                        }
                                    }
                                } else {
                                    await this.markOrderFailed(chunk[0].offline_client_uuid, chunkErr.message);
                                    totalFailed++;
                                    allResults.push({
                                        offline_client_uuid: chunk[0].offline_client_uuid,
                                        status: 'rejected',
                                        sync_status: 'failed',
                                        failed: true,
                                        error: chunkErr.message,
                                    });
                                }
                            } else {
                                throw chunkErr;
                            }
                        }
                    }

                    const remainingPending = await this.getPendingCount();
                    const remainingFailed = await this.getFailedCount();
                    syncCountState(remainingPending, tenantId, null, remainingFailed);

                    console.log(`[OFFLINE POS] Sinkronisasi selesai: ${totalSynced} berhasil, ${totalFailed} dikarantina.`);
                    if (totalSynced > 0) {
                        window.dispatchEvent(new CustomEvent('offline-orders-synced', { detail: { count: totalSynced } }));
                        if (window.Livewire) {
                            window.Livewire.dispatch('offline-orders-synced', { count: totalSynced });
                        }
                    }

                    return {
                        status: totalFailed > 0 ? (totalSynced > 0 ? 'partial' : 'failed') : 'success',
                        data: {
                            synced_count: totalSynced,
                            failed_count: totalFailed,
                            results: allResults,
                        },
                    };
                } catch (err) {
                    const remainingPending = await this.getPendingCount().catch(() => cachedPendingCount);
                    const remainingFailed = await this.getFailedCount().catch(() => cachedFailedCount);
                    syncCountState(remainingPending, tenantId, null, remainingFailed);
                    console.error('[OFFLINE POS] Gagal melakukan sinkronisasi batch:', err);
                    throw err;
                }
            })();

            syncPromise = run;
            try {
                return await run;
            } finally {
                syncPromise = null;
            }
        },

        async notifyQueueChanged() {
            try {
                const rows = await this.getAllOrdersForActiveTenant();
                const pendingCount = rows.filter(r => r.sync_status === 'pending').length;
                const failedCount = rows.filter(r => r.sync_status === 'failed').length;
                syncCountState(pendingCount, null, null, failedCount);
                return pendingCount;
            } catch (_) {
                return cachedPendingCount;
            }
        }
    };

    // Deteksi logout: peringatan antrean luring sinkron & tutup handle database seketika
    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (form && typeof form.getAttribute === 'function') {
            const action = form.getAttribute('action') || '';
            if (action.includes('logout')) {
                const tenantId = getActiveTenantId();
                if (tenantId) {
                    const storedCount = parseInt(localStorage.getItem(`apeiron_pos_pending_count_${tenantId}`) || '0', 10) || 0;
                    const count = Math.max(cachedPendingCount, storedCount) + cachedFailedCount;
                    if (count > 0) {
                        const ok = window.confirm(`Peringatan: Ada ${count} transaksi offline yang belum tersinkronisasi. Pastikan sinkronisasi selesai sebelum berganti kasir. Tetap logout?`);
                        if (!ok) {
                            e.preventDefault();
                            e.stopPropagation();
                            return;
                        }
                    }
                }
                ApeironOfflinePos.closeDatabase();
            }
        }
    }, true);

    // Bubble-phase purge setelah seluruh handler konfirmasi (termasuk dirty cart) lolos
    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (!form || typeof form.getAttribute !== 'function') return;
        const action = form.getAttribute('action') || '';
        if (!action.includes('logout') || e.defaultPrevented) return;

        e.preventDefault();
        Promise.race([
            ApeironOfflinePos.purgeDatabase(),
            new Promise((resolve) => setTimeout(resolve, 400))
        ]).finally(() => {
            HTMLFormElement.prototype.submit.call(form);
        });
    }, false);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            if (getActiveTenantId()) {
                ApeironOfflinePos.notifyQueueChanged();
            }
        });
    } else if (getActiveTenantId()) {
        ApeironOfflinePos.notifyQueueChanged();
    }

    window.addEventListener('apeiron-logout', () => {
        void ApeironOfflinePos.purgeDatabase();
    });

    window.addEventListener('beforeunload', () => {
        ApeironOfflinePos.closeDatabase();
    });

    // Event listener deteksi jaringan otomatis
    window.addEventListener('online', () => {
        ApeironOfflinePos.isOnline = true;
        console.log('[OFFLINE POS] Status jaringan: ONLINE. Memicu auto-sync...');
        window.dispatchEvent(new CustomEvent('pos-connectivity-changed', { detail: { online: true } }));
        ApeironOfflinePos.syncPendingOrders().catch(e => console.error(e));
    });

    window.addEventListener('offline', () => {
        ApeironOfflinePos.isOnline = false;
        console.warn('[OFFLINE POS] Status jaringan: OFFLINE. Mengaktifkan mode kasir luring.');
        window.dispatchEvent(new CustomEvent('pos-connectivity-changed', { detail: { online: false } }));
    });

    window.ApeironOfflinePos = ApeironOfflinePos;

})(window);
