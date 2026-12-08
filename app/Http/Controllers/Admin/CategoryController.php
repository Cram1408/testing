<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Support\ImageUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class CategoryController extends Controller
{
    public function index()
    {
        $categories = Category::withCount('products')->orderBy('sort_order')->paginate(10);
        return view('admin.categories.index', compact('categories'));
    }

    public function create()
    {
        return view('admin.categories.create');
    }

    public function store(Request $request)
    {
        $validated = $this->validateCategory($request);
        $imagePath = $request->hasFile('image') ? $request->file('image')->store('categories', 'public') : null;

        try {
            Category::create($this->categoryAttributes($validated, $request, $imagePath));
        } catch (Throwable $e) {
            if ($imagePath) {
                Storage::disk('public')->delete($imagePath);
            }
            throw $e;
        }

        return redirect()->route('admin.categories.index')->with('success', 'Category created successfully.');
    }

    public function edit($category)
    {
        // BUG-072: resolved after authorisation middleware.
        $category = Category::findOrFail($category);
        return view('admin.categories.edit', compact('category'));
    }

    public function update(Request $request, $category)
    {
        $category = Category::findOrFail($category);
        $validated = $this->validateCategory($request, $category);

        $oldImagePath = $category->image;
        $newImagePath = $request->hasFile('image') ? $request->file('image')->store('categories', 'public') : null;

        try {
            $category->update($this->categoryAttributes($validated, $request, $newImagePath ?? $oldImagePath));
        } catch (Throwable $e) {
            if ($newImagePath) {
                Storage::disk('public')->delete($newImagePath);
            }
            throw $e;
        }

        // BUG-053: remove the replaced upload (previously orphaned).
        if ($newImagePath && $oldImagePath !== $newImagePath) {
            ImageUrl::deleteUploadedIfUnreferenced($oldImagePath);
        }

        return redirect()->route('admin.categories.index')->with('success', 'Category updated successfully.');
    }

    public function destroy($category)
    {
        $category = Category::findOrFail($category);

        if ($category->products()->count() > 0) {
            return back()->with('error', 'Cannot delete category that still contains products. Please reassign or delete products first.');
        }

        $imagePath = $category->image;
        $category->delete();
        ImageUrl::deleteUploadedIfUnreferenced($imagePath);

        return redirect()->route('admin.categories.index')->with('success', 'Category deleted successfully.');
    }

    private function validateCategory(Request $request, ?Category $category = null): array
    {
        $validated = $request->validate([
            'name'        => 'required|string|max:100',
            'slug'        => 'nullable|string|max:100',
            'description' => 'nullable|string|max:5000',
            'image'       => 'nullable|image|max:2048',
            'sort_order'  => 'nullable|integer|min:0|max:100000',
            'is_active'   => 'nullable|boolean',
        ]);

        // BUG-062: uniqueness on the normalised slug actually stored.
        $slug = Str::slug(! empty($validated['slug']) ? $validated['slug'] : $validated['name']);
        if ($slug === '') {
            throw ValidationException::withMessages(['slug' => 'A valid slug could not be generated from the name.']);
        }
        $slugTaken = Category::where('slug', $slug)
            ->when($category, fn ($q) => $q->where('id', '!=', $category->id))
            ->exists();
        if ($slugTaken) {
            throw ValidationException::withMessages(['slug' => 'This slug is already used by another category.']);
        }
        $validated['slug'] = $slug;

        return $validated;
    }

    private function categoryAttributes(array $validated, Request $request, ?string $imagePath): array
    {
        return [
            'name'        => $validated['name'],
            'slug'        => $validated['slug'],
            'description' => $validated['description'] ?? null,
            'image'       => $imagePath,
            'sort_order'  => $validated['sort_order'] ?? 0,
            'is_active'   => $request->boolean('is_active', true),
        ];
    }
}
