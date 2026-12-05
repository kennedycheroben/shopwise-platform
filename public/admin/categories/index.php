<?php
require dirname(__DIR__, 3) . '/app/bootstrap.php';
require dirname(__DIR__, 3) . '/app/views/admin/guard.php';

use App\Services\CategoryService;
use App\Services\Permissions;
use App\Services\AdminAuthService;

Permissions::require('categories.manage');
$currentUser = AdminAuthService::user();
$uploadMaxBytes = (int)($appConfig['uploads']['max_file_size'] ?? 5242880);
$uploadLimitMb = rtrim(rtrim(number_format($uploadMaxBytes / 1048576, 1, '.', ''), '0'), '.');

// Process POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Forbidden: Invalid CSRF token.');
    }

    $action = $_POST['action'] ?? '';
    $actorId = (int)$currentUser['id'];
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    try {
        if ($action === 'create') {
            $payload = [
                'name'        => $_POST['name'] ?? '',
                'parent_id'   => $_POST['parent_id'] ?? null,
                'description' => $_POST['description'] ?? '',
                'sort_order'  => $_POST['sort_order'] ?? 0,
                'is_active'   => $_POST['is_active'] ?? null,
            ];
            $newId = CategoryService::create($payload, $actorId, $ip);
            if (!empty($_FILES['image']) && is_int($_FILES['image']['error'] ?? null) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
                try {
                    CategoryService::uploadImage($newId, $_FILES['image'], $actorId, $ip);
                } catch (\Throwable $e) {
                    // Keep creation atomic from the operator's point of view: if the
                    // image cannot be stored, remove the just-created empty category.
                    try {
                        CategoryService::delete($newId, $actorId, $ip);
                    } catch (\Throwable $cleanupError) {
                        // Best effort; surface the original upload error below.
                    }
                    throw $e;
                }
            }
            flash_set('success', 'Category created successfully.');
        } elseif ($action === 'update') {
            $catId = (int)($_POST['id'] ?? 0);
            $payload = [
                'name'        => $_POST['name'] ?? '',
                'parent_id'   => $_POST['parent_id'] ?? null,
                'description' => $_POST['description'] ?? '',
                'sort_order'  => $_POST['sort_order'] ?? 0,
                'is_active'   => $_POST['is_active'] ?? null,
            ];
            CategoryService::update($catId, $payload, $actorId, $ip);

            if (!empty($_POST['remove_image'])) {
                CategoryService::removeImage($catId, $actorId, $ip);
            } elseif (!empty($_FILES['image']) && is_int($_FILES['image']['error'] ?? null) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
                CategoryService::uploadImage($catId, $_FILES['image'], $actorId, $ip);
            }
            flash_set('success', 'Category updated successfully.');
        } elseif ($action === 'remove_image') {
            $catId = (int)($_POST['id'] ?? 0);
            CategoryService::removeImage($catId, $actorId, $ip);
            flash_set('success', 'Category image removed.');
        } elseif ($action === 'delete') {
            // Delete requires categories.delete permission (Admin only)
            Permissions::require('categories.delete');
            $catId = (int)($_POST['id'] ?? 0);
            CategoryService::delete($catId, $actorId, $ip);
            flash_set('success', 'Category deleted successfully.');
        } elseif ($action === 'toggle') {
            $catId = (int)($_POST['id'] ?? 0);
            $cat = CategoryService::find($catId);
            if ($cat) {
                CategoryService::update($catId, ['is_active' => $cat['is_active'] ? 0 : 1], $actorId, $ip);
                flash_set('success', 'Category status updated.');
            }
        }
    } catch (\Throwable $e) {
        flash_set('error', $e->getMessage());
    }

    redirect('admin/categories/');
}

$categories = CategoryService::getAll();
$pageTitle = 'Categories';

require dirname(__DIR__, 3) . '/app/views/admin/layout.php';
?>

<div class="main-content page-categories">
    <!-- Page Header -->
    <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div>
            <h1 class="page-title">Category Management</h1>
            <nav class="breadcrumb">
                <a href="<?= e(url('admin/')) ?>" class="breadcrumb-item">Dashboard</a>
                <span class="breadcrumb-item">Catalog</span>
                <span class="breadcrumb-item active">Categories</span>
            </nav>
        </div>
        <div>
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createCategoryModal">
                <i class="bi bi-plus-lg me-1"></i> Add Category
            </button>
        </div>
    </div>

    <?php $flashSuccess = flash_get('success'); if ($flashSuccess): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i> <?= e($flashSuccess) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php $flashError = flash_get('error'); if ($flashError): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i> <?= e($flashError) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- Categories Card -->
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <div>
                <h5 class="card-title mb-0">Product Categories</h5>
                <p class="card-subtitle mb-0 text-muted" style="font-size: 13px;">Manage category hierarchy, display ordering, and visibility across the storefront.</p>
            </div>
            <span class="badge rounded-pill bg-light text-dark border"><?= count($categories) ?> total</span>
        </div>
        <div class="card-body p-0">
            <?php if (empty($categories)): ?>
                <div class="text-center py-5">
                    <i class="bi bi-folder2-open text-muted" style="font-size: 3rem;"></i>
                    <h5 class="mt-3">No categories found</h5>
                    <p class="text-muted">Get started by creating your first product category.</p>
                    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#createCategoryModal">
                        <i class="bi bi-plus-lg me-1"></i> Add Category
                    </button>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 50px;">Order</th>
                                <th style="width: 64px;">Image</th>
                                <th>Category Name</th>
                                <th>URL Slug</th>
                                <th>Parent</th>
                                <th class="text-center" style="width: 110px;">Products</th>
                                <th class="text-center" style="width: 100px;">Status</th>
                                <th class="text-end" style="width: 140px;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($categories as $cat): ?>
                                <tr>
                                    <td>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis"><?= (int)$cat['sort_order'] ?></span>
                                    </td>
                                    <td>
                                        <div style="width: 44px; height: 44px; border-radius: var(--radius-sm); overflow: hidden; background: var(--background-color); display: flex; align-items: center; justify-content: center; border: 1px solid var(--border-color);">
                                            <?php if (!empty($cat['image'])): ?>
                                                <img src="<?= e(product_image_url($cat['image'])) ?>" alt="<?= e($cat['name']) ?>" style="width: 100%; height: 100%; object-fit: cover;">
                                            <?php else: ?>
                                                <i class="bi bi-image text-muted"></i>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="fw-semibold text-dark">
                                            <?= e($cat['name']) ?>
                                        </div>
                                        <?php if (!empty($cat['description'])): ?>
                                            <small class="text-muted text-truncate d-inline-block" style="max-width: 320px;"><?= e($cat['description']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center gap-1">
                                            <code class="text-secondary bg-light px-2 py-1 rounded border" style="font-size: 12px;"><?= e($cat['slug']) ?></code>
                                            <span class="badge bg-light text-muted border" style="font-size: 10px;" title="System-generated immutable slug">
                                                <i class="bi bi-lock-fill"></i> Auto
                                            </span>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if (!empty($cat['parent_name'])): ?>
                                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">
                                                <i class="bi bi-arrow-return-right me-1"></i><?= e($cat['parent_name']) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="text-muted" style="font-size: 12px;">Top Level</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge rounded-pill bg-light text-dark border"><?= (int)$cat['product_count'] ?></span>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($cat['is_active']): ?>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle">Active</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary-subtle text-muted border border-secondary-subtle">Inactive</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <div class="d-inline-flex gap-1">
                                            <button type="button" 
                                                    class="btn btn-outline-secondary btn-sm edit-cat-btn"
                                                    data-id="<?= (int)$cat['id'] ?>"
                                                    data-name="<?= e($cat['name']) ?>"
                                                    data-slug="<?= e($cat['slug']) ?>"
                                                    data-parent-id="<?= (int)($cat['parent_id'] ?? 0) ?>"
                                                    data-description="<?= e($cat['description'] ?? '') ?>"
                                                    data-sort-order="<?= (int)$cat['sort_order'] ?>"
                                                    data-is-active="<?= (int)$cat['is_active'] ?>"
                                                    data-image="<?= e($cat['image'] ?? '') ?>"
                                                    data-image-url="<?= e(!empty($cat['image']) ? product_image_url($cat['image']) : '') ?>"
                                                    title="Edit Category">
                                                <i class="bi bi-pencil"></i>
                                            </button>

                                            <?php if (Permissions::can('categories.delete')): ?>
                                                <button type="button" 
                                                        class="btn btn-outline-danger btn-sm delete-cat-btn"
                                                        data-id="<?= (int)$cat['id'] ?>"
                                                        data-name="<?= e($cat['name']) ?>"
                                                        data-product-count="<?= (int)$cat['product_count'] ?>"
                                                        title="Delete Category">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Create Category Modal -->
<div class="modal fade" id="createCategoryModal" tabindex="-1" aria-labelledby="createCategoryModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form action="<?= e(url('admin/categories/')) ?>" method="POST" enctype="multipart/form-data" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create">
            <div class="modal-header">
                <h5 class="modal-title" id="createCategoryModalLabel">Add New Category</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label for="create_name" class="form-label">Category Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="create_name" name="name" required placeholder="e.g. Traditional Fabrics">
                </div>
                <div class="mb-3">
                    <label class="form-label text-muted d-flex justify-content-between align-items-center">
                        <span>URL Slug</span>
                        <span class="badge bg-light text-muted border"><i class="bi bi-lock-fill me-1"></i>System Generated</span>
                    </label>
                    <div class="input-group">
                        <span class="input-group-text bg-light text-muted" style="font-size: 13px;">/category/</span>
                        <input type="text" class="form-control bg-light text-muted" id="create_slug_preview" readonly placeholder="auto-generated-from-name" disabled>
                    </div>
                    <div class="form-text">Generated automatically from the category name. URL slugs are permanent and immutable once created.</div>
                </div>
                <div class="mb-3">
                    <label for="create_parent_id" class="form-label">Parent Category</label>
                    <select class="form-select" id="create_parent_id" name="parent_id">
                        <option value="">None (Top-Level Category)</option>
                        <?php foreach ($categories as $pCat): ?>
                            <option value="<?= (int)$pCat['id'] ?>"><?= e($pCat['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label for="create_description" class="form-label">Description</label>
                    <textarea class="form-control" id="create_description" name="description" rows="3" placeholder="Brief summary of items in this category"></textarea>
                </div>
                <div class="mb-3">
                    <label for="create_image" class="form-label">Category Image</label>
                    <input class="form-control" type="file" id="create_image" name="image" accept="image/jpeg,image/png,image/webp" data-max-bytes="<?= (int)$uploadMaxBytes ?>" data-preview="create_image_preview">
                    <div class="form-text">Optional. JPG, PNG, or WebP up to <?= e($uploadLimitMb) ?>MB.</div>
                    <div class="mt-2 d-none" id="create_image_preview_wrap">
                        <img id="create_image_preview" src="" alt="Category image preview" style="max-height: 120px; max-width: 100%; border-radius: var(--radius-sm); border: 1px solid var(--border-color);">
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label for="create_sort_order" class="form-label">Sort Order</label>
                        <input type="number" class="form-control" id="create_sort_order" name="sort_order" value="0">
                        <div class="form-text">Lower numbers appear first.</div>
                    </div>
                    <div class="col-md-6 mb-3 d-flex align-items-center pt-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="create_is_active" name="is_active" value="1" checked>
                            <label class="form-check-label" for="create_is_active">Active & Visible</label>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Category</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Category Modal -->
<div class="modal fade" id="editCategoryModal" tabindex="-1" aria-labelledby="editCategoryModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form action="<?= e(url('admin/categories/')) ?>" method="POST" enctype="multipart/form-data" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" id="edit_id">
            <div class="modal-header">
                <h5 class="modal-title" id="editCategoryModalLabel">Edit Category</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label for="edit_name" class="form-label">Category Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="edit_name" name="name" required>
                </div>
                <div class="mb-3">
                    <label class="form-label text-muted d-flex justify-content-between align-items-center">
                        <span>URL Slug</span>
                        <span class="badge bg-light text-muted border"><i class="bi bi-lock-fill me-1"></i>Immutable</span>
                    </label>
                    <div class="input-group">
                        <span class="input-group-text bg-light text-muted" style="font-size: 13px;">/category/</span>
                        <input type="text" class="form-control bg-light text-muted" id="edit_slug_display" readonly disabled>
                    </div>
                    <div class="form-text">Category URL slugs are permanent to maintain SEO ranking and prevent breaking customer links. Renaming this category will not alter its slug.</div>
                </div>
                <div class="mb-3">
                    <label for="edit_parent_id" class="form-label">Parent Category</label>
                    <select class="form-select" id="edit_parent_id" name="parent_id">
                        <option value="">None (Top-Level Category)</option>
                        <?php foreach ($categories as $pCat): ?>
                            <option value="<?= (int)$pCat['id'] ?>" class="parent-opt-<?= (int)$pCat['id'] ?>"><?= e($pCat['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label for="edit_description" class="form-label">Description</label>
                    <textarea class="form-control" id="edit_description" name="description" rows="3"></textarea>
                </div>
                <div class="mb-3">
                    <label for="edit_image" class="form-label">Category Image</label>
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <img id="edit_image_current" src="" alt="Current category image" class="d-none" style="height: 56px; width: 56px; object-fit: cover; border-radius: var(--radius-sm); border: 1px solid var(--border-color);">
                        <span id="edit_image_empty" class="text-muted small">No image uploaded.</span>
                    </div>
                    <input class="form-control" type="file" id="edit_image" name="image" accept="image/jpeg,image/png,image/webp" data-max-bytes="<?= (int)$uploadMaxBytes ?>" data-preview="edit_image_preview">
                    <div class="form-text">Upload a new image to replace the current one. JPG, PNG, or WebP up to <?= e($uploadLimitMb) ?>MB.</div>
                    <div class="mt-2 d-none" id="edit_image_preview_wrap">
                        <img id="edit_image_preview" src="" alt="New category image preview" style="max-height: 120px; max-width: 100%; border-radius: var(--radius-sm); border: 1px solid var(--border-color);">
                    </div>
                    <div class="form-check mt-2 d-none" id="edit_remove_image_wrap">
                        <input class="form-check-input" type="checkbox" id="edit_remove_image" name="remove_image" value="1">
                        <label class="form-check-label small text-danger" for="edit_remove_image">Remove the current category image</label>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label for="edit_sort_order" class="form-label">Sort Order</label>
                        <input type="number" class="form-control" id="edit_sort_order" name="sort_order">
                    </div>
                    <div class="col-md-6 mb-3 d-flex align-items-center pt-3">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="edit_is_active" name="is_active" value="1">
                            <label class="form-check-label" for="edit_is_active">Active & Visible</label>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteCategoryModal" tabindex="-1" aria-labelledby="deleteCategoryModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form action="<?= e(url('admin/categories/')) ?>" method="POST" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" id="delete_id">
            <div class="modal-header">
                <h5 class="modal-title text-danger" id="deleteCategoryModalLabel">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i> Delete Category
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>Are you sure you want to permanently delete category <strong id="delete_name"></strong>?</p>
                <div class="alert alert-warning mb-0" style="font-size: 13px;">
                    <i class="bi bi-info-circle me-1"></i> Note: A category cannot be deleted if it contains active products or child subcategories.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger">Delete Category</button>
            </div>
        </form>
    </div>
</div>

<?php
$pageScripts = <<<HTML
<script>
document.addEventListener('DOMContentLoaded', function () {
    // Live preview for auto-generated slug in create modal
    const nameInput = document.getElementById('create_name');
    const slugPreview = document.getElementById('create_slug_preview');
    if (nameInput && slugPreview) {
        nameInput.addEventListener('input', function () {
            let text = this.value.toLowerCase();
            text = text.replace(/['’`]/g, '');
            text = text.replace(/[^a-z0-9]+/g, '-');
            text = text.replace(/^-+|-+$/g, '');
            slugPreview.value = text || 'auto-generated-from-name';
        });
    }

    // Edit category modal population
    const editModal = new bootstrap.Modal(document.getElementById('editCategoryModal'));
    document.querySelectorAll('.edit-cat-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            const id = this.getAttribute('data-id');
            const name = this.getAttribute('data-name');
            const slug = this.getAttribute('data-slug');
            const parentId = this.getAttribute('data-parent-id');
            const desc = this.getAttribute('data-description');
            const sort = this.getAttribute('data-sort-order');
            const active = this.getAttribute('data-is-active') === '1';
            const imageUrl = this.getAttribute('data-image-url') || '';

            document.getElementById('edit_id').value = id;
            document.getElementById('edit_name').value = name;
            const slugDisplay = document.getElementById('edit_slug_display');
            if (slugDisplay) {
                slugDisplay.value = slug;
            }
            document.getElementById('edit_parent_id').value = parentId && parentId !== '0' ? parentId : '';
            document.getElementById('edit_description').value = desc;
            document.getElementById('edit_sort_order').value = sort;
            document.getElementById('edit_is_active').checked = active;

            // Reset the image controls for this category.
            const editImageInput = document.getElementById('edit_image');
            if (editImageInput) editImageInput.value = '';
            const previewWrap = document.getElementById('edit_image_preview_wrap');
            if (previewWrap) previewWrap.classList.add('d-none');
            const removeWrap = document.getElementById('edit_remove_image_wrap');
            const removeCheckbox = document.getElementById('edit_remove_image');
            if (removeCheckbox) removeCheckbox.checked = false;
            if (removeWrap) removeWrap.classList.toggle('d-none', !imageUrl);
            const currentImg = document.getElementById('edit_image_current');
            const emptyLabel = document.getElementById('edit_image_empty');
            if (currentImg && emptyLabel) {
                if (imageUrl) {
                    currentImg.src = imageUrl;
                    currentImg.classList.remove('d-none');
                    emptyLabel.classList.add('d-none');
                } else {
                    currentImg.removeAttribute('src');
                    currentImg.classList.add('d-none');
                    emptyLabel.classList.remove('d-none');
                }
            }

            // Prevent selecting itself as parent
            document.querySelectorAll('#edit_parent_id option').forEach(opt => {
                opt.disabled = (opt.value === id);
            });

            editModal.show();
        });
    });

    // Delete category modal
    const deleteModal = new bootstrap.Modal(document.getElementById('deleteCategoryModal'));
    document.querySelectorAll('.delete-cat-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            const id = this.getAttribute('data-id');
            const name = this.getAttribute('data-name');
            document.getElementById('delete_id').value = id;
            document.getElementById('delete_name').textContent = name;
            deleteModal.show();
        });
    });

    // Image selection: validate size and show a local preview before upload.
    document.querySelectorAll('input[type="file"][data-preview]').forEach(function (input) {
        input.addEventListener('change', function () {
            const previewId = input.getAttribute('data-preview');
            const preview = document.getElementById(previewId);
            const wrap = preview ? preview.closest('[id$="_preview_wrap"]') : null;
            const maxBytes = parseInt(input.getAttribute('data-max-bytes') || '0', 10);

            if (!input.files || input.files.length === 0) {
                if (wrap) wrap.classList.add('d-none');
                return;
            }

            const file = input.files[0];
            if (maxBytes > 0 && file.size > maxBytes) {
                alert('"' + file.name + '" exceeds the ' + (maxBytes / 1048576).toFixed(1) + 'MB limit.');
                input.value = '';
                if (wrap) wrap.classList.add('d-none');
                return;
            }
            if (!/^image\/(jpeg|png|webp)$/.test(file.type)) {
                alert('Please select a JPG, PNG, or WebP image.');
                input.value = '';
                if (wrap) wrap.classList.add('d-none');
                return;
            }

            if (preview && wrap) {
                preview.src = URL.createObjectURL(file);
                wrap.classList.remove('d-none');
            }
        });
    });
});
</script>
HTML;

require dirname(__DIR__, 3) . '/app/views/admin/footer.php';
