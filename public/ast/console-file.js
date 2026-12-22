var _encok_tokens = (typeof _session_token_encdio !== 'undefined' && _session_token_encdio) ? _session_token_encdio : (_encok_tokens || '');
function csdUid() {
    try {
        if (typeof _csd_uid !== 'undefined' && _csd_uid) return String(_csd_uid);
        return sessionStorage.getItem('user') || '';
    } catch (e) { return ''; }
}
function csdToken() {
    if (_encok_tokens) return _encok_tokens;
    if (typeof _session_token_encdio !== 'undefined' && _session_token_encdio) {
        _encok_tokens = _session_token_encdio;
        return _encok_tokens;
    }
    return '';
}
function csdEnsureToken() {
    var token = csdToken();
    if (token) return Promise.resolve(token);
    return fetch('/upload/token', { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.json().catch(function () { return {}; }); })
        .then(function (data) {
            if (data && data.success && data.token) {
                _session_token_encdio = data.token;
                _encok_tokens = data.token;
                return data.token;
            }
            return '';
        })
        .catch(function () { return ''; });
}
function csdToast(message, type) {
    if (window.UI && typeof UI.toast === 'function') { UI.toast(message, type || 'info'); return; }
    if (window.Qmsg) {
        if (type === 'error' && Qmsg.error) Qmsg.error(message);
        else if (Qmsg.success) Qmsg.success(message);
    }
}
function csdBusy(button, busy) {
    if (!button) return;
    if (busy) {
        button.setAttribute('data-busy', '1');
        button.disabled = true;
    } else {
        button.removeAttribute('data-busy');
        button.disabled = false;
    }
}
var dic_folder_id = document.getElementById('file-list-header-andmoreset').getAttribute('data-root');
function handleUpload() {
    if (window.UploadQueue) {
        window.UploadQueue.open();
        return;
    }
    UI.toast('上传任务暂不可用，请刷新页面后重试。', 'error');
}
function bind_2_check_ifnewfileiploadprepare(container) {
    let tooltip = null;
    container.addEventListener('mouseenter', function () {
        const progressBar = container.querySelector('.progress-bar');
        if (!progressBar) {
            return;
        }
        const progress = progressBar.style.width;
        tooltip = document.createElement('div');
        tooltip.className = 'custom-tooltip';
        tooltip.style.position = 'absolute';
        tooltip.style.top = `${container.getBoundingClientRect().top + window.scrollY}px`;
        tooltip.style.left = `${container.getBoundingClientRect().right + 10}px`;
        tooltip.style.backgroundColor = '#009688';
        tooltip.style.color = '#fff';
        tooltip.style.padding = '5px 10px';
        tooltip.style.borderRadius = '4px';
        tooltip.style.fontSize = '12px';
        tooltip.style.zIndex = '1000';
        tooltip.textContent = progress;
        document.body.appendChild(tooltip);
        const updateTooltip = () => {
            if (tooltip) {
                const newProgress = progressBar.style.width;
                tooltip.textContent = newProgress;
            }
        };
        setInterval(updateTooltip, 500);
    });
    container.addEventListener('mousemove', function (event) {
        if (tooltip) {
            tooltip.style.top = `${event.clientY + 10}px`;
            tooltip.style.left = `${event.clientX + 10}px`;
        }
    });
    container.addEventListener('mouseleave', function () {
        if (tooltip) {
            document.body.removeChild(tooltip);
            tooltip = null;
        }
    });
}
function handleFileSelect(event) {
    const files = event.target && event.target.files ? Array.from(event.target.files) : [];
    if (!files.length || !window.CSDTransfer || !window.UploadQueue) {
        if (!window.CSDTransfer || !window.UploadQueue) UI.toast('上传暂不可用，请刷新页面后重试。', 'error');
        return;
    }
    const hideEl = document.getElementById('upload-hide-in-space');
    window.UploadQueue.addFiles(files, {
        dic: dic_folder_id,
        hideInSpace: !!(hideEl && hideEl.checked)
    });
    event.target.value = '';
}
function formatFileSize(bytes) {
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let unitIndex = 0;
    while (bytes >= 1024 && unitIndex < units.length - 1) {
        bytes /= 1024;
        unitIndex++;
    }
    return `${bytes.toFixed(2)} ${units[unitIndex]}`;
}
function newchoose_onefile_toupload() {
    document.getElementById('fileInputElement').click();
}
document.addEventListener('DOMContentLoaded', function () {
    document.getElementById('uploadButtons').addEventListener('click', handleUpload);
    document.getElementById('fileInput').addEventListener('click', newchoose_onefile_toupload);
    document.getElementById('fileInputElement').addEventListener('change', handleFileSelect);
    function subimt_request(url, data) {
        const form = document.createElement('form');
        form.setAttribute('method', 'POST');
        form.setAttribute('action', url);
        form.setAttribute('style', 'display:none;');
        for (const key in data) {
            const input = document.createElement('input');
            input.setAttribute('type', 'hidden');
            input.setAttribute('name', key);
            input.setAttribute('value', data[key]);
            form.appendChild(input);
        }
        document.body.appendChild(form);
        form.submit();
    }
    document.querySelectorAll('.dic-name').forEach(function (btn) {
        btn.addEventListener('click', () => {
            var fileId = btn.getAttribute('data-fileid');
            var filename = btn.getAttribute('data-name');
            subimt_request(window.location.href, { 'pathid': fileId, 'pathname': filename, 'redirect': 'upload.php' });
        });
    });
    if (document.querySelector('.file-back') != null) {
        document.querySelector('.file-back').addEventListener('click', () => {
            subimt_request(window.location.href, { 'pathid': '@left-back', 'pathname': '@left-back', 'redirect': 'upload.php' });
        });
    }
    async function startDownload(fileId, filename, sizeBytes, pwd) {
        const progressBar = document.getElementById(`progressbar_${fileId}`);
        if (progressBar) progressBar.style.width = '0%';
        const notice = window.UI && UI.downloadNotice
            ? UI.downloadNotice({
                name: filename,
                onRetry: function () { startDownload(fileId, filename, sizeBytes, pwd); }
            })
            : null;
        try {
            await window.CSDTransfer.download({
                id: fileId,
                pwd: pwd,
                name: filename,
                size: parseInt(sizeBytes, 10) || 0,
                progressBar: progressBar
            });
            if (progressBar) progressBar.style.width = '100%';
            if (notice) notice.done();
        } catch (error) {
            if (notice) notice.failed();
        }
    }
    document.querySelectorAll('#download_ico_one_file').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var fileId = btn.getAttribute('data-fileid');
            var filename = btn.getAttribute('data-name');
            var filesizes_bytes = btn.getAttribute('data-sizes');
            if (!window.CSDTransfer) {
                Swal.fire('下载暂不可用', '请稍后重试。', 'error');
                return;
            }
            UI.confirm({
                title: '下载文件',
                message: filename + '\n该文件需要提取码吗？',
                confirmText: '无需提取码',
                cancelText: '输入提取码'
            }).then(function (noCode) {
                if (noCode) {
                    startDownload(fileId, filename, filesizes_bytes, 'no_pwd');
                    return;
                }
                UI.prompt({ title: '提取码', placeholder: '请输入提取码' }).then(function (pwd) {
                    if (pwd) startDownload(fileId, filename, filesizes_bytes, pwd);
                });
            });
        });
    });

    document.querySelectorAll('.progress-container').forEach((container) => {
        bind_2_check_ifnewfileiploadprepare(container);
    });

    document.querySelectorAll('.file-name-container').forEach(container => {
        container.addEventListener('mouseenter', () => {
            const filenameshow = container.getAttribute('data-name');
            tooltip = document.createElement('div');
            tooltip.className = 'custom-tooltip';
            tooltip.style.position = 'absolute';
            tooltip.style.top = `${container.getBoundingClientRect().top + window.scrollY}px`;
            tooltip.style.left = `${container.getBoundingClientRect().right + 10}px`;
            tooltip.style.backgroundColor = '#009688';
            tooltip.style.color = '#fff';
            tooltip.style.padding = '5px 10px';
            tooltip.style.borderRadius = '4px';
            tooltip.style.fontSize = '12px';
            tooltip.style.zIndex = '1000';
            tooltip.textContent = filenameshow;
            document.body.appendChild(tooltip);
        });
        container.addEventListener('mousemove', function (event) {
            if (tooltip) {
                tooltip.style.top = `${event.clientY + 10}px`;
                tooltip.style.left = `${event.clientX + 10}px`;
            }
        });
        container.addEventListener('mouseleave', function () {
            if (tooltip) {
                document.body.removeChild(tooltip);
                tooltip = null;
            }
        });
    });
});
function fetch_reason_report_submit(fileid, trigger) {
    csdEnsureToken().then(function (token) {
        if (!token) { csdToast('登录状态已失效，请重新登录后操作。', 'warning'); csdBusy(trigger, false); return; }
        fetch('/apicommand/delete/', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ fileid: fileid, token: token })
        })
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    if (!response.ok && data.success === undefined) data.success = false;
                    return data;
                });
            })
            .then(function (data) {
                if (data.success) {
                    csdToast('文件已移入回收站。', 'success');
                    setTimeout(function () { window.location.reload(); }, 900);
                } else {
                    csdToast('删除未完成，请稍后重试。', 'error');
                    csdBusy(trigger, false);
                }
            })
            .catch(function () {
                csdToast('网络异常，删除未完成，请稍后重试。', 'error');
                csdBusy(trigger, false);
            });
    });
}
document.querySelectorAll('#report_ico_one_file').forEach((item) => {
    item.addEventListener('click', function () {
        csdEnsureToken().then(function (token) {
            if (!token) {
                csdToast('请先登录后再操作。', 'warning');
                return;
            }
            const row = item.closest('.file-item');
            const item2 = row ? row.querySelector('.file-name-container') : null;
            if (!item2) return;
            var file_name_o = item2.getAttribute('data-name');
            var file_ids_o = item2.getAttribute('data-fileid');
            UI.confirm({
                title: '移入回收站',
                message: '文件《' + file_name_o + '》将移入回收站，30 天内可恢复。',
                confirmText: '确认删除',
                danger: true
            }).then(function (ok) {
                if (ok) {
                    csdBusy(item, true);
                    fetch_reason_report_submit(file_ids_o, item);
                }
            });
        });
    });
});
function fetch_package_delete_folder(myid, folderid, trigger) {
    csdEnsureToken().then(function (token) {
        if (!token) { csdToast('登录状态已失效，请重新登录后操作。', 'warning'); csdBusy(trigger, false); return; }
        fetch('/apicommand/deletedic/', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ token: token, myid: myid, fatherid: folderid })
        })
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    if (!response.ok && data.success === undefined) data.success = false;
                    return data;
                });
            })
            .then(function (data) {
                if (data.success) {
                    csdToast('卷宗已移入回收站。', 'success');
                    setTimeout(function () { window.location.reload(); }, 900);
                } else {
                    csdToast('删除未完成，请稍后重试。', 'error');
                    csdBusy(trigger, false);
                }
            })
            .catch(function () {
                csdToast('网络异常，删除未完成，请稍后重试。', 'error');
                csdBusy(trigger, false);
            });
    });
}
document.querySelectorAll('#report_ico_one_folder').forEach((item) => {
    item.addEventListener('click', function () {
        csdEnsureToken().then(function (token) {
            if (!token) {
                csdToast('请先登录后再操作。', 'warning');
                return;
            }
            const row = item.closest('.file-item');
            const item2 = row ? row.querySelector('.dic-name') : null;
            if (!item2) return;
            var file_name_o = item2.getAttribute('data-name');
            var file_ids_o = item2.getAttribute('data-fileid');
            UI.confirm({
                title: '移入回收站',
                message: '卷宗《' + file_name_o + '》及其内容将移入回收站，30 天内可恢复。',
                confirmText: '确认删除',
                danger: true
            }).then(function (ok) {
                if (ok) {
                    csdBusy(item, true);
                    fetch_package_delete_folder(file_ids_o, file_ids_o, item);
                }
            });
        });
    });
});
function fetch_package_new_folder(foldername, fatherids, trigger) {
    csdEnsureToken().then(function (token) {
        if (!token) { csdToast('登录状态已失效，请重新登录后操作。', 'warning'); csdBusy(trigger, false); return; }
        fetch('/apicommand/extheme/', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ token: token, newname: foldername, fatherid: fatherids })
        })
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    if (!response.ok && data.success === undefined) data.success = false;
                    return data;
                });
            })
            .then(function (data) {
                if (data.success) {
                    csdToast('卷宗已创建。', 'success');
                    setTimeout(function () { window.location.reload(); }, 900);
                } else {
                    csdToast('创建失败，请稍后重试。', 'error');
                    csdBusy(trigger, false);
                }
            })
            .catch(function () {
                csdToast('网络异常，创建未完成，请稍后重试。', 'error');
                csdBusy(trigger, false);
            });
    });
}
document.getElementById('newfolder-backage').addEventListener('click', function () {
    const trigger = this;
    const fatherfolderid = document.getElementById('file-list-header-andmoreset').getAttribute('data-root');
    UI.prompt({ title: '新建卷宗', message: '请输入卷宗名称', placeholder: '卷宗名称' }).then(function (value) {
        if (value === null || value === undefined) return;
        const subdirectoryName = String(value).trim();
        if (subdirectoryName !== '') {
            csdBusy(trigger, true);
            fetch_package_new_folder(subdirectoryName, fatherfolderid, trigger);
        } else {
            csdToast('卷宗名不能为空。', 'warning');
        }
    });
});

document.getElementById('newfoldernamesubmit').addEventListener('click', function () {
    const button = this;
    const newname = document.getElementById('foldernamenew').value;
    if (newname.trim() === '') {
        csdToast('卷宗名不能为空。', 'warning');
        return;
    }
    const folderid = document.getElementById('newfoldernamesubmit').getAttribute('data-fileid');
    const iconEl = document.getElementById('foldericonnew');
    const icon = iconEl ? iconEl.value : '';
    csdBusy(button, true);
    csdEnsureToken().then(function (token) {
        if (!token) { csdToast('登录状态已失效，请重新登录后操作。', 'warning'); csdBusy(button, false); return; }
        fetch('/apicommand/updatefoldername/', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ token: token, newname: newname.trim(), fileid: folderid, icon: icon })
        })
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    if (!response.ok && data.success === undefined) data.success = false;
                    return data;
                });
            })
            .then(function (data) {
                if (data.success) {
                    $("#pop1_updatename_folder").hide();
                    csdToast('卷宗设置已保存。', 'success');
                    setTimeout(function () { window.location.reload(); }, 900);
                } else {
                    csdToast('保存失败，请稍后重试。', 'error');
                    csdBusy(button, false);
                }
            })
            .catch(function () {
                csdToast('网络异常，保存未完成，请稍后重试。', 'error');
                csdBusy(button, false);
            });
    });
});
document.getElementById('newfilenamesubmit').addEventListener('click', function () {
    const button = this;
    const newname = document.getElementById('filenamenew').value;
    let newpwd = document.getElementById('filepwdnew').value;
    if (newname.trim() === '') {
        csdToast('文件名不能为空。', 'warning');
        return;
    }
    if (newpwd.trim() === '' || newpwd.trim() === null) {
        newpwd = 'null';
    }
    const fileid = document.getElementById('newfilenamesubmit').getAttribute('data-fileid');
    const tagsEl = document.getElementById('filetags');
    const tags = tagsEl ? tagsEl.value : '';
    const remarkEl = document.getElementById('fileremarknew');
    const remark = remarkEl ? remarkEl.value.trim() : '';
    const starEl = document.getElementById('filestarnednew');
    const starred = starEl && starEl.checked ? 1 : 0;
    const hideEl = document.getElementById('filehideinspace');
    csdBusy(button, true);
    csdEnsureToken().then(function (token) {
        if (!token) { csdToast('登录状态已失效，请重新登录后操作。', 'warning'); csdBusy(button, false); return; }
        fetch('/apicommand/update/', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                token: token,
                newname: newname.trim(),
                fileid: fileid,
                newpwd: newpwd,
                tags: tags,
                remark: remark,
                starred: starred,
                hide_in_space: hideEl && hideEl.checked ? 1 : 0
            })
        })
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    if (!response.ok && data.success === undefined) data.success = false;
                    return data;
                });
            })
            .then(function (data) {
                if (data.success) {
                    $("#pop1_updatename_file").hide();
                    csdToast('档案设置已保存。', 'success');
                    setTimeout(function () { window.location.reload(); }, 900);
                } else {
                    csdToast('保存失败，请检查填写内容后重试。', 'error');
                    csdBusy(button, false);
                }
            })
            .catch(function () {
                csdToast('网络异常，保存未完成，请稍后重试。', 'error');
                csdBusy(button, false);
            });
    });
});
document.querySelectorAll('#edit_ico_one_folder').forEach((item) => {
    item.addEventListener('click', function () {
        $(document).ready(function () {
            $("#pop1_updatename_folder").show();
            const row = item.closest('.file-item');
            const item2 = row ? row.querySelector('.dic-name') : null;
            if (!item2) return;
            var file_ids_o = item2.getAttribute('data-fileid');
            document.getElementById('newfoldernamesubmit').setAttribute('data-fileid', file_ids_o);
            document.getElementById('foldernamenew').value = item2.getAttribute('data-name') || '';
            const iconEl = document.getElementById('foldericonnew');
            if (iconEl) iconEl.value = item2.getAttribute('data-icon') || '';
            $("#pop1_updatename_folder_falsebtn").off('click').on('click', function () {
                $("#pop1_updatename_folder").hide();
            });
        });
    });
});
document.querySelectorAll('#edit_ico_one_file').forEach((item) => {
    item.addEventListener('click', function () {
        $(document).ready(function () {
            $("#pop1_updatename_file").show();
            const row = item.closest('.file-item');
            const item2 = row ? row.querySelector('.file-name-container') : null;
            if (!item2) return;
            var file_ids_o = item2.getAttribute('data-fileid');
            var file_name_o = item2.getAttribute('data-name');
            document.getElementById('filenamenew').value = file_name_o;
            const tagsEl = document.getElementById('filetags');
            if (tagsEl) tagsEl.value = item2.getAttribute('data-tags') || '';
            const pwdEl = document.getElementById('filepwdnew');
            if (pwdEl) {
                const pwdValue = item2.getAttribute('data-pwd');
                pwdEl.value = (pwdValue && pwdValue !== 'null') ? pwdValue : '';
            }
            const remarkEl = document.getElementById('fileremarknew');
            if (remarkEl) remarkEl.value = item2.getAttribute('data-remark') || '';
            const starEl = document.getElementById('filestarnednew');
            if (starEl) starEl.checked = item2.getAttribute('data-starred') === '1';
            const hideEl = document.getElementById('filehideinspace');
            if (hideEl) hideEl.checked = item2.getAttribute('data-hide-in-space') === '1';
            document.getElementById('newfilenamesubmit').setAttribute('data-fileid', file_ids_o);
            $("#pop2_updatename_folder_falsebtn").off('click').on('click', function () {
                $("#pop1_updatename_file").hide();
            });
        });
    });
});
document.querySelectorAll('[data-star-toggle]').forEach(function (button) {
    button.addEventListener('click', function () {
        if (button.getAttribute('data-busy') === '1') return;
        const row = button.closest('.file-item');
        const container = row ? row.querySelector('.file-name-container') : null;
        if (!container) return;
        const fileId = button.getAttribute('data-fileid') || container.getAttribute('data-fileid');
        const next = button.getAttribute('data-starred') === '1' ? 0 : 1;
        csdBusy(button, true);
        csdEnsureToken().then(function (token) {
            if (!token) {
                csdToast('登录状态已失效，请重新登录后操作。', 'warning');
                csdBusy(button, false);
                return;
            }
            fetch('/apicommand/starfile/', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ token: token, fileid: fileId, starred: next ? 1 : 0 })
            })
                .then(function (r) {
                    return r.json().catch(function () { return {}; }).then(function (data) {
                        if (!r.ok && data.success === undefined) data.success = false;
                        return data;
                    });
                })
                .then(function (data) {
                    if (!data.success) {
                        csdToast('星标设置未保存，请稍后重试。', 'error');
                        csdBusy(button, false);
                        return;
                    }
                    button.setAttribute('data-starred', next ? '1' : '0');
                    button.textContent = next ? '★' : '☆';
                    button.setAttribute('aria-label', next ? '取消星标' : '设为星标');
                    button.title = next ? '取消星标' : '设为星标';
                    container.setAttribute('data-starred', next ? '1' : '0');
                    if (row) row.classList.toggle('is-starred', next === 1);
                    const nameEl = row ? row.querySelector('.file-name') : null;
                    if (nameEl) {
                        let mark = nameEl.querySelector('.p3-star-mark');
                        if (next === 1 && !mark) {
                            mark = document.createElement('span');
                            mark.className = 'p3-star-mark';
                            mark.setAttribute('aria-label', '已加星标');
                            mark.textContent = '★';
                            nameEl.insertBefore(mark, nameEl.firstChild);
                        } else if (next === 0 && mark) {
                            mark.remove();
                        }
                    }
                    csdToast(next ? '已设为星标。' : '已取消星标。', 'success');
                    csdBusy(button, false);
                })
                .catch(function () {
                    csdToast('网络异常，星标设置未保存，请稍后重试。', 'error');
                    csdBusy(button, false);
                });
        });
    });
});
function changefolderorfileinfolder(ido, idt, opinionwhat,opinionwhat2, trigger) {
    csdBusy(trigger, true);
    csdEnsureToken().then(function (token) {
        if (!token) { csdToast('登录状态已失效，请重新登录后操作。', 'warning'); csdBusy(trigger, false); return; }
        fetch('/apicommand/updatefolder/', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                token: token,
                opinion: opinionwhat,
                id1: ido,
                id2: idt,
                id3: opinionwhat2
            })
        })
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    if (!response.ok && data.success === undefined) data.success = false;
                    return data;
                });
            })
            .then(function (data) {
                if (data.success) {
                    csdToast('存放位置已更新。', 'success');
                    setTimeout(function () { window.location.reload(); }, 900);
                } else {
                    csdToast('移动未完成，请稍后重试。', 'error');
                    csdBusy(trigger, false);
                }
            })
            .catch(function () {
                csdToast('网络异常，移动未完成，请稍后重试。', 'error');
                csdBusy(trigger, false);
            });
    });
}
document.addEventListener("DOMContentLoaded", () => {
    const fileList = document.querySelector(".file-list");
    const draggables = fileList.querySelectorAll("[draggable='true']");
    let draggedItem = null;
    draggables.forEach((item) => {
        item.addEventListener("dragstart", (e) => {
            draggedItem = item;
            e.dataTransfer.effectAllowed = "move";
        });
        item.addEventListener("dragover", (e) => {
            e.preventDefault();
            e.dataTransfer.dropEffect = "move";
            item.classList.add("over");
        });
        item.addEventListener("dragleave", () => {
            item.classList.remove("over");
        });
        item.addEventListener("drop", (e) => {
            e.preventDefault();
            item.classList.remove("over");
            if (draggedItem !== item) {
                if (item.classList.contains('file-name-container') || draggedItem.classList.contains('file-back')) {
                    csdToast('不能移动到文件内。', 'warning');
                    return;
                }
                var opinion = null;
                var opinion2 = null;
                if (draggedItem.classList.contains('file-name-container')) {
                    opinion = 'fi';
                } else if (draggedItem.classList.contains('dic-name')) {
                    opinion = 'fo';
                }
                if (item.classList.contains('file-back')) {
                    opinion = 'fl';
                    if (draggedItem.classList.contains('file-name-container')) {
                        opinion2 = 'fi';
                    } else if (draggedItem.classList.contains('dic-name')) {
                        opinion2 = 'fo';
                    }
                }
                const draggedItemDataId = draggedItem.getAttribute('data-fileid');
                const dropItemDataId = item.getAttribute('data-fileid');
                UI.confirm({
                    title: '移动条目',
                    message: '确认更改该条目的存放位置？',
                    confirmText: '确认移动'
                }).then(function (ok) {
                    if (ok) {
                        changefolderorfileinfolder(draggedItemDataId, dropItemDataId, opinion, opinion2, item);
                    }
                });
            }
        });
        item.addEventListener("dragend", () => {
            draggedItem = null;
            draggables.forEach((item) => {
                item.classList.remove("over");
            });
        });
    });
});