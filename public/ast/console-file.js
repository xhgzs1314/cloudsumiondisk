var _encok_tokens = _session_token_encdio;
var status_doneupload = true;
var file_id = null;
var dic_folder_id = document.getElementById('file-list-header-andmoreset').getAttribute('data-root');
async function handleUpload() {
    if (!status_doneupload) {
        Swal.fire({
            icon: 'error',
            title: 'Oops...',
            text: 'Please wait for the previous upload to complete!',
        });
        return;
    }

    function getiploadingspeeding(fileSize) {
        if (fileSize < 1024 * 1024) {
            return 100;
        } else if (fileSize < 1024 * 1024 * 10) {
            return 1024;
        } else if (fileSize < 1024 * 1024 * 100) {
            return 8192;
        } else {
            return 16384;
        }
    }
    function generateUniqueID(file) {
        const timestamp = Date.now();
        const randomString = Math.random().toString(36).substring(2, 10);
        const fileName = file.name;
        const fileSize = file.size;
        const fileType = file.type;
        const uniqueID = `${timestamp}-${fileName}-${fileSize}-${fileType}-${randomString}`;
        return uniqueID;
    }
    function func_feak_loadScript(src) {
        return new Promise((resolve, reject) => {
            const script = document.createElement("script");
            script.src = src;
            script.id = "layui-script";
            script.onload = () => resolve();
            script.onerror = () => reject(new Error(`Failed to load script: ${src}`));
            document.head.appendChild(script);
        });
    }
    function func_feck_loadcss(src) {
        return new Promise((resolve, reject) => {
            const link = document.createElement("link");
            link.rel = "stylesheet";
            link.id = "layui-css";
            link.href = src;
            link.onload = () => resolve();
            link.onerror = () => reject(new Error(`Failed to load CSS: ${src}`));
            document.head.appendChild(link);
        });
    }
    const progressBar = document.getElementById('progressBar');
    const statusText = document.getElementById('statusText');
    const fileInput = document.getElementById('fileInputElement');
    let input_pwd = 'null';//document.getElementById('inputs_pwdfile').value;
    const file = fileInput.files[0];
    if (!file) {
        Swal.fire({
            icon: 'error',
            title: 'Oops...',
            text: 'Please select a file to upload!',
        });
        return;
    }
    const totalSize = file.size;
    if (input_pwd.length > 6) {
        Swal.fire({
            icon: 'error',
            title: 'Oops...',
            text: 'The password is too long!',
        });
        return;
    }
    if (input_pwd === '' || input_pwd === null) {
        input_pwd = 'null';
    }
    const speedInput = getiploadingspeeding(totalSize);
    const uploadSpeed = parseFloat(speedInput) * 1024;
    if (!uploadSpeed || uploadSpeed <= 0) {
        Swal.fire({
            icon: 'error',
            title: 'Oops...',
            text: 'Please enter a valid upload speed!',
        });
        return;
    }
    let uploadedSize = 0;
    const chunkSize = Math.min(5 * 1024 * 1024, totalSize);
    const chunks = Math.ceil(totalSize / chunkSize);
    const reader = new FileReader();
    reader.onload = function (e) {
        const chunkData = e.target.result;
        if (status_doneupload) {
            file_id = generateUniqueID(file);
            status_doneupload = false;
            document.getElementById('uploadButtons').disabled = true;
            uploadChunk(chunkData, uploadedSize, totalSize, input_pwd, file_id, dic_folder_id);
        } else {
            uploadChunk(chunkData, uploadedSize, totalSize, input_pwd, file_id, dic_folder_id);
        }
    };
    function uploadChunk(chunkData, startByte, totalSize, input_pwds, users_fromadmingetid, dic_folder_id) {
        const progressBar = document.getElementById('progressbar_notok_upload');
        progressBar.style.width = `0%`;
        var userid = sessionStorage.getItem('user');
        if (userid === null || userid === undefined || userid === '') {
            userid = 'visitor';
        }
        const chunkIndex = Math.floor(startByte / chunkSize) + 1;
        fetch('/upload/', {
            method: 'POST',
            headers: {
                'Content-Range': `bytes ${startByte}-${startByte + chunkData.byteLength - 1}/${totalSize}`,
                'Content-Type': 'application/octet-stream; charset=ISO-8859-1',
                'X-File-Type': encodeURIComponent(file.type),
                'X-File-Name': encodeURIComponent(file.name),
                'x-file-token-s': _encok_tokens,
                'x-file-token-e': userid,
                'x-file-password': input_pwds,
                'x-file-chunkindex': chunkIndex,
                'x-file-totalchunks': chunks,
                'x-file-uploadid': encodeURIComponent(users_fromadmingetid),
                'x-file-sizeall': file.size,
                'x-file-dicid': dic_folder_id
            },
            body: chunkData
        })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    uploadedSize += chunkData.byteLength;
                    const progress = (uploadedSize / totalSize) * 100;
                    progressBar.style.width = `${progress}%`;
                    if (uploadedSize < totalSize) {
                        setTimeout(() => {
                            readNextChunk();
                        }, chunkData.byteLength / uploadSpeed * 1000);
                    } else {
                        status_doneupload = true;
                        document.getElementById('uploadButtons').disabled = false;
                        Swal.fire('上传完成', '这个文件被成功上传', 'success');
                        setTimeout(() => {
                            window.location.reload();
                        }, 2500);
                    }
                } else {
                    Swal.fire('上传失败', '在上传过程中出了点小插曲呢', 'error');
                    status_doneupload = true;
                    document.getElementById('uploadButtons').disabled = false;
                }
            })
            .catch(error => {
                Swal.fire('Error', 'An error occurred during the upload process.' + error.message, 'error');
                status_doneupload = true;
                document.getElementById('uploadButtons').disabled = false;
            });
    }

    function readNextChunk() {
        const start = uploadedSize;
        const end = Math.min(start + chunkSize, totalSize);
        reader.readAsArrayBuffer(file.slice(start, end));
    }
    readNextChunk();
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
    if (document.querySelector('[axsi-notupload]')) {
        document.querySelector('[axsi-notupload]').remove();
    }
    function bytestomb(bytes) {
        return (bytes / (1024 * 1024)).toFixed(2);
    }
    const file = event.target.files[0];
    if (!file) {
        return;
    }

    var typeoffile = file.type;
    if (file.type === '' || file.type === null || file.type === undefined) {
        typeoffile = 'application/octet-stream';
    }
    const newfileitem = document.createElement('div');
    newfileitem.classList.add('file-item');
    newfileitem.setAttribute('axsi-notupload', false);
    const fileNameContainer = document.createElement('div');
    fileNameContainer.classList.add('file-name-container');
    fileNameContainer.setAttribute('data-name', file.name);
    const fileName = document.createElement('span');
    fileName.classList.add('file-name');
    const icon = document.createElement('i');
    icon.classList.add('fa', 'fa-ban');
    icon.setAttribute('aria-hidden', 'true');
    fileName.appendChild(icon);
    const fileNameText = document.createTextNode(file.name.length > 25 ? file.name.substring(0, 25) + '...' : file.name);
    fileName.appendChild(fileNameText);
    fileNameContainer.appendChild(fileName);
    const downloadIcon = document.createElement('i');
    downloadIcon.classList.add('fa', 'fa-download');
    downloadIcon.setAttribute('id', 'download_ico_one_file');
    downloadIcon.setAttribute('data-sizes', bytestomb(file.size));
    downloadIcon.setAttribute('data-name', file.name);
    downloadIcon.setAttribute('data-fileid', 'notok_upload');
    const editIcon = document.createElement('i');
    editIcon.classList.add('fa', 'fa-cog');
    editIcon.setAttribute('id', 'edit_ico_one_file');
    const reportIcon = document.createElement('i');
    reportIcon.classList.add('fa', 'fa-remove');
    reportIcon.setAttribute('id', 'report_ico_one_file');
    const fileDate = document.createElement('span');
    fileDate.classList.add('file-date');
    fileDate.textContent = new Date(file.lastModified).toLocaleString();
    newfileitem.appendChild(fileNameContainer);
    newfileitem.appendChild(fileDate);
    const progressContainer = document.createElement('div');
    progressContainer.classList.add('progress-container');
    const progressBar = document.createElement('div');
    progressBar.classList.add('progress-bar');
    progressBar.id = 'progressbar_notok_upload';
    progressContainer.appendChild(progressBar);
    newfileitem.appendChild(progressContainer);
    const fileListContainer = document.querySelector('.file-list');
    fileListContainer.appendChild(newfileitem);
    bind_2_check_ifnewfileiploadprepare(progressContainer);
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
    document.querySelectorAll('#download_ico_one_file').forEach(function (btn) {
        btn.addEventListener('click', async () => {
            var fileId = btn.getAttribute('data-fileid');
            var filename = btn.getAttribute('data-name');
            var filesizes_bytes = btn.getAttribute('data-sizes');
            var pwd = null;
            const results = await Swal.fire({
                title: 'AuthCode-Pwd',
                input: 'select',
                inputOptions: {
                    'Verify the extraction code': 'Verify the extraction code',
                    'No extraction code': 'No extraction code'
                },
                showCancelButton: true,
                inputValidator: (value) => {
                    return new Promise((resolve) => {
                        if (value === 'Verify the extraction code') {
                            Swal.fire({
                                title: 'Enter AuthCode for PWD',
                                input: 'text',
                                inputPlaceholder: 'Enter code',
                                showCancelButton: true
                            }).then((result) => {
                                if (result.isConfirmed && result.value) {
                                    pwd = result.value;
                                } else {
                                    pwd = '';
                                }
                                newftch_file_pull(fileId, pwd, filesizes_bytes);
                            });
                        } else if (value === 'No extraction code') {
                            pwd = 'no_pwd';
                            resolve();
                        } else {
                            resolve('You must make a selection!');
                        }
                    });
                }
            });

            if (!results.isConfirmed) {
                return;
            }

            if (pwd === null) {
                return;
            }

            async function newftch_file_pull(fileId, pwd, filesizes_bytess) {
                if (pwd === '') {
                    return;
                }
                Qmsg.success('下载中...', '请稍等一会...');
                const progressBar = document.getElementById(`progressbar_${fileId}`);
                progressBar.style.width = '0%';
                try {
                    const response = await fetch(`/files/?${fileId}&pwd=${pwd}`);
                    if (!response.ok) {
                        throw new Error(`HTTP error! status: ${response.status}`);
                    }
                    const contentLength = parseInt(filesizes_bytess);
                    let receivedBytes = 0;
                    if (isNaN(contentLength) || contentLength <= 0) {
                        throw new Error('The download failed!File size is unknown!');
                    }
                    const reader = response.body.getReader();
                    const stream = new ReadableStream({
                        start(controller) {
                            function push() {
                                reader.read().then(({
                                    done,
                                    value
                                }) => {
                                    if (done) {
                                        controller.close();
                                        return;
                                    }
                                    receivedBytes += value.length;
                                    const progress = (receivedBytes / contentLength) * 100;
                                    progressBar.style.width = `${progress.toFixed(2)}%`;
                                    controller.enqueue(value);
                                    push();
                                }).catch(err => {
                                    Swal.fire('Download Failed', err.message, 'error');
                                    controller.close();
                                });
                            }
                            push();
                        }
                    });

                    const newResponse = new Response(stream);
                    const blob = await newResponse.blob();
                    const url = window.URL.createObjectURL(blob);
                    const a = document.createElement('a');
                    a.href = url;
                    a.download = filename;
                    document.body.appendChild(a);
                    a.click();
                    document.body.removeChild(a);
                    window.URL.revokeObjectURL(url);
                    progressBar.style.width = '100%';
                    Swal.fire('下载完成', '文件已保存', 'success');
                } catch (error) {
                    Swal.fire('下载失败', error.message, 'error');
                }
            }
            newftch_file_pull(fileId, pwd, filesizes_bytes);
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
                Swal.fire('Error', '删除失败，请稍后再试。' + data.message, 'error');
            }
        })
        .catch(error => {
            Swal.fire('Error', '删除失败，请稍后再试。' + error, 'error');
        });
}
document.querySelectorAll('#report_ico_one_file').forEach((item) => {
    item.addEventListener('click', function () {
        var userid = sessionStorage.getItem('user');
        if (userid === null || userid === undefined) {
            Swal.fire('Error', '请先登录', 'error');
            return;
        }
        if (_session_token_encdio === null || _session_token_encdio === undefined) {
            Swal.fire('Error', '请先登录', 'error');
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
            confirmButtonText: 'Yes, delete it!'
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
                Swal.fire('Deleted!', '目录已被删除。', 'success');
                setTimeout(function () { window.location.reload(); }, 2000);
            } else {
                Swal.fire({
                    title: 'Error!',
                    text: data.message,
                    icon: 'error'
                });
            }
        })
        .catch(error => {
            Swal.fire({
                title: 'Error!',
                text: error.message,
                icon: 'error'
            });
        });
}
document.querySelectorAll('#report_ico_one_folder').forEach((item) => {
    item.addEventListener('click', function () {
        var userid = sessionStorage.getItem('user');
        if (userid === null || userid === undefined) {
            Swal.fire('Error', '请先登录', 'error');
            return;
        }
        if (_session_token_encdio === null || _session_token_encdio === undefined) {
            Swal.fire('Error', '请先登录', 'error');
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
            confirmButtonText: 'Yes, delete it!'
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
                Swal.fire('Created!', `子目录"${foldername}"已创建。`, 'success');
                setTimeout(() => {
                    window.location.reload();
                }, 2500);
            } else {
                Swal.fire({
                    title: 'Error!',
                    text: data.message,
                    icon: 'error'
                });
            }
        })
        .catch(error => {
            Swal.fire({
                title: 'Error!',
                text: error.message,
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
        confirmButtonText: 'Create',
        cancelButtonText: 'Cancel'
    }).then((result) => {
        if (result.isConfirmed) {
            const subdirectoryName = result.value;
            if (subdirectoryName.trim() !== '') {
                fetch_package_new_folder(subdirectoryName, fatherfolderid);
            } else {
                Swal.fire('Error', '文件夹名不能为空。', 'error');
            }
        } else {
            Swal.fire('Cancelled', '文件夹创建已取消。', 'error');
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
                    title: 'Error!',
                    text: data.message,
                    icon: 'error'
                });
            }
        })
        .catch(error => {
            Swal.fire({
                title: 'Error!',
                text: error.message,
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
    const userid = sessionStorage.getItem('user');
    var data = {
        userid: userid,
        token: _encok_tokens,
        newname: newname,
        fileid: fileid,
        newpwd: newpwd,
        tags: tags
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
                    title: 'Error!',
                    text: data.message,
                    icon: 'error'
                });
            }
        })
        .catch(error => {
            Swal.fire({
                title: 'Error!',
                text: error.message,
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
                    title: 'Error!',
                    text: data.message,
                    icon: 'error'
                });
            }
        })
        .catch(error => {
            Swal.fire({
                title: 'Error!',
                text: error.message,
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
                    confirmButtonText: '是，移动它！'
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