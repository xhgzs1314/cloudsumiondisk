var _encok_tokens = _session_token_encdio;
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
function fetch_reason_report_submit(fileid) {
    const data = {
        fileid: fileid,
        userid: sessionStorage.getItem('user'),
        token: _encok_tokens
    };
    fetch('/apicommand/delete/', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json'
        },
        body: JSON.stringify(data)
    })
        .then(response => {
            if (!response.ok) {
                throw new Error('Network response was not ok ' + response.statusText);
            }
            return response.json();
        })
        .then(data => {
            if (data.success) {
                Swal.fire('成功', '文件已删除', 'success');
                setTimeout(() => {
                    window.location.reload();
                }, 2000);
            } else {
                Swal.fire('操作失败', '删除未完成，请稍后重试。', 'error');
            }
        })
        .catch(error => {
            Swal.fire('操作失败', '网络异常，请稍后重试。', 'error');
        });
}
document.querySelectorAll('#report_ico_one_file').forEach((item) => {
    item.addEventListener('click', function () {
        var userid = sessionStorage.getItem('user');
        if (userid === null || userid === undefined) {
            Swal.fire('提示', '请先登录。', 'error');
            return;
        }
        if (_session_token_encdio === null || _session_token_encdio === undefined) {
            Swal.fire('提示', '请先登录。', 'error');
            return;
        }
        const row = item.closest('.file-item');
        const item2 = row ? row.querySelector('.file-name-container') : null;
        if (!item2) return;
        var file_name_o = item2.getAttribute('data-name');
        var file_ids_o = item2.getAttribute('data-fileid');
        Swal.fire({
            title: '确定要删除该文件吗？',
            text: "文件名：" + file_name_o,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#3085d6',
            cancelButtonColor: '#d33',
            confirmButtonText: '确认删除'
        }).then((result) => {
            if (result.isConfirmed) {
                fetch_reason_report_submit(file_ids_o);
            }
        });
    });
});
function fetch_package_delete_folder(myid, folderid) {
    var userid = sessionStorage.getItem('user');
    var data = {
        userid: userid,
        token: _encok_tokens,
        myid: myid,
        fatherid: folderid
    }
    fetch('/apicommand/deletedic/', {
        method: "POST",
        headers: {
            "Content-Type": "application/json"
        },
        body: JSON.stringify(data)
    })
        .then(response => {
            if (!response.ok) {
                throw new Error("Network response was not ok");
            }
            return response.json();
        })
        .then(data => {
            if (data.success) {
                Swal.fire('删除成功', '目录已删除。', 'success');
                setTimeout(function () { window.location.reload(); }, 2000);
            } else {
                Swal.fire({
                    title: '操作失败',
                    text: '请稍后重试。',
                    icon: 'error'
                });
            }
        })
        .catch(error => {
            Swal.fire({
                title: '操作失败',
                text: '网络异常，请稍后重试。',
                icon: 'error'

            });
        });
}
document.querySelectorAll('#report_ico_one_folder').forEach((item) => {
    item.addEventListener('click', function () {
        var userid = sessionStorage.getItem('user');
        if (userid === null || userid === undefined) {
            Swal.fire('提示', '请先登录。', 'error');
            return;
        }
        if (_session_token_encdio === null || _session_token_encdio === undefined) {
            Swal.fire('提示', '请先登录。', 'error');
            return;
        }
        const row = item.closest('.file-item');
        const item2 = row ? row.querySelector('.dic-name') : null;
        if (!item2) return;
        var file_name_o = item2.getAttribute('data-name');
        var file_ids_o = item2.getAttribute('data-fileid');
        Swal.fire({
            title: '确定要删除该文件夹吗？',
            text: "文件夹名：" + file_name_o,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#3085d6',
            cancelButtonColor: '#d33',
            confirmButtonText: '确认删除'
        }).then((result) => {
            if (result.isConfirmed) {
                fetch_package_delete_folder(file_ids_o, file_ids_o);
            }
        });
    });
});
function fetch_package_new_folder(foldername, fatherids) {
    var userid = sessionStorage.getItem('user');
    var data = {
        userid: userid,
        token: _encok_tokens,
        newname: foldername,
        fatherid: fatherids
    }

    fetch('/apicommand/extheme/', {
        method: "POST",
        headers: {
            "Content-Type": "application/json"
        },
        body: JSON.stringify(data)
    })
        .then(response => {
            if (!response.ok) {
                throw new Error("Network response was not ok");
            }
            return response.json();
        })
        .then(data => {
            if (data.success) {
                Swal.fire('创建成功', `目录“${foldername}”已创建。`, 'success');
                setTimeout(() => {
                    window.location.reload();
                }, 2500);
            } else {
                Swal.fire({
                    title: '操作失败',
                    text: '请稍后重试。',
                    icon: 'error'
                });
            }
        })
        .catch(error => {
            Swal.fire({
                title: '操作失败',
                text: '网络异常，请稍后重试。',
                icon: 'error'

            });
        });
}
document.getElementById('newfolder-backage').addEventListener('click', function () {
    const fatherfolderid = document.getElementById('file-list-header-andmoreset').getAttribute('data-root');
    Swal.fire({
        title: '创建新文件夹',
        input: 'text',
        inputPlaceholder: '文件夹名',
        showCancelButton: true,
        confirmButtonText: '创建',
        cancelButtonText: '取消'
    }).then((result) => {
        if (result.isConfirmed) {
            const subdirectoryName = result.value;
            if (subdirectoryName.trim() !== '') {
                fetch_package_new_folder(subdirectoryName, fatherfolderid);
            } else {
                Swal.fire('Error', '文件夹名不能为空。', 'error');
            }
        } else {
            Swal.fire('已取消', '未创建文件夹。', 'info');
        }
    });
});

document.getElementById('newfoldernamesubmit').addEventListener('click', function () {
    const newname = document.getElementById('foldernamenew').value;
    if (newname.trim() === '') {
        Qmsg.error('文件夹名不能为空');
        return;
    }
    const folderid = document.getElementById('newfoldernamesubmit').getAttribute('data-fileid');
    const iconEl = document.getElementById('foldericonnew');
    const icon = iconEl ? iconEl.value : '';
    const userid = sessionStorage.getItem('user');
    var data = {
        userid: userid,
        token: _encok_tokens,
        newname: newname,
        fileid: folderid,
        icon: icon
    }
    $("#pop1_updatename_folder").hide();
    fetch('/apicommand/updatefoldername/', {
        method: "POST",
        headers: {
            "Content-Type": "application/json"
        },
        body: JSON.stringify(data)
    })
        .then(response => {
            if (!response.ok) {
                throw new Error("Network response was not ok");
            }
            return response.json();
        })
        .then(data => {
            if (data.success) {
                Qmsg.success('文件夹名已更新');
                setTimeout(() => {
                    window.location.reload();
                }, 2500);
            } else {
                Swal.fire({
                    title: '操作失败',
                    text: '请稍后重试。',
                    icon: 'error'
                });
            }
        })
        .catch(error => {
            Swal.fire({
                title: '操作失败',
                text: '网络异常，请稍后重试。',
                icon: 'error'

            });
        });
});
document.getElementById('newfilenamesubmit').addEventListener('click', function () {
    const newname = document.getElementById('filenamenew').value;
    let newpwd = document.getElementById('filepwdnew').value;
    if (newname.trim() === '') {
        Qmsg.error('文件名不能为空');
        return;
    }
    if (newpwd.trim() === '' || newpwd.trim() === null) {
        newpwd = 'null';
    }
    const fileid = document.getElementById('newfilenamesubmit').getAttribute('data-fileid');
    const tagsEl = document.getElementById('filetags');
    const tags = tagsEl ? tagsEl.value : '';
    const hideEl = document.getElementById('filehideinspace');
    const userid = sessionStorage.getItem('user');
    var data = {
        userid: userid,
        token: _encok_tokens,
        newname: newname,
        fileid: fileid,
        newpwd: newpwd,
        tags: tags,
        hide_in_space: hideEl && hideEl.checked ? 1 : 0
    }
    $("#pop1_updatename_file").hide();
    fetch('/apicommand/update/', {
        method: "POST",
        headers: {
            "Content-Type": "application/json"
        },
        body: JSON.stringify(data)
    })
        .then(response => {
            if (!response.ok) {
                throw new Error("Network response was not ok");
            }
            return response.json();
        })
        .then(data => {
            if (data.success) {
                Qmsg.success('文件属性已更新');
                setTimeout(() => {
                    window.location.reload();
                }, 2500);
            } else {
                Swal.fire({
                    title: '操作失败',
                    text: '请稍后重试。',
                    icon: 'error'
                });
            }
        })
        .catch(error => {
            Swal.fire({
                title: '操作失败',
                text: '网络异常，请稍后重试。',
                icon: 'error'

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
            if (pwdEl) pwdEl.value = '';
            const hideEl = document.getElementById('filehideinspace');
            if (hideEl) hideEl.checked = item2.getAttribute('data-hide-in-space') === '1';
            document.getElementById('newfilenamesubmit').setAttribute('data-fileid', file_ids_o);
            $("#pop2_updatename_folder_falsebtn").off('click').on('click', function () {
                $("#pop1_updatename_file").hide();
            });
        });
    });
});
function changefolderorfileinfolder(ido, idt, opinionwhat,opinionwhat2) {
    const userid = sessionStorage.getItem('user');
    var data = {
        userid: userid,
        token: _encok_tokens,
        opinion: opinionwhat,
        id1: ido,
        id2: idt,
        id3: opinionwhat2
    }
    fetch('/apicommand/updatefolder/', {
        method: "POST",
        headers: {
            "Content-Type": "application/json"
        },
        body: JSON.stringify(data)
    })
        .then(response => {
            if (!response.ok) {
                throw new Error("Network response was not ok");
            }
            return response.json();
        })
        .then(data => {
            if (data.success) {
                Qmsg.success('资源位置已更新');
                setTimeout(() => {
                    window.location.reload();
                }, 2500);
            } else {
                Swal.fire({
                    title: '操作失败',
                    text: '请稍后重试。',
                    icon: 'error'
                });
            }
        })
        .catch(error => {
            Swal.fire({
                title: '操作失败',
                text: '网络异常，请稍后重试。',
                icon: 'error'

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
                    Qmsg.error('不能移动到文件内');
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
                Swal.fire({
                    title: '确定要移动吗？',
                    text: "这将更改文件的位置",
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#3085d6',
                    cancelButtonColor: '#d33',
                    confirmButtonText: '确认移动'
                }).then((result) => {
                    if (result.isConfirmed) {
                        changefolderorfileinfolder(draggedItemDataId, dropItemDataId, opinion, opinion2);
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