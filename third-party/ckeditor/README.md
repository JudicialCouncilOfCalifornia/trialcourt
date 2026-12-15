# CKEditor 4 plugins

Composer installs these ZIPs from the checkout because the original download
URLs redirect to the CKEditor homepage. The archives came from Composer's
cache for `https://download.ckeditor.com/<plugin>/releases/<filename>`.
The only change was removing the embedded `.git` directory from
`inserthtml4x_2.0_0.zip`.

When replacing a release, verify the archive contents, update its path and
`shasum` in `composer.json`, and refresh the package in `composer.lock`.
