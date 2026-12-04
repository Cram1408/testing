<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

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

        Category::create($this->categoryAttributes($validated, $request, $imagePath));

        return redirect()->route('admin.categories.index')->with('success', 'Category created successfully.');
    }

    public function edit(Category $category)
    {
        return view('admin.categories.edit', compact('category'));
    }

    public function update(Request $request, Category $category)
    {
        $validated = $this->validateCategory($request, $category->id);
        $imagePath = $request->hasFile('image') ? $request->file('image')->store('categories', 'public') : $category->image;

        $category->update($this->categoryAttributes($validated, $request, $imagePath));

        return redirect()->route('admin.categories.index')->with('success', 'Category updated successfully.');
    }

    public function destroy(Category $category)
    {
        if ($category->products()->count() > 0) {
            return back()->with('error', 'Cannot delete category that still contains products. Please reassign or delete products first.');
        }

        $category->delete();
        return redirect()->route('admin.categories.index')->with('success', 'Category deleted successfully.');
    }

    private function validateCategory(Request $request, ?int $ignoreId = null): array
    {
        $uniqueSlug = $ignoreId ? 'unique:categories,slug,' . $ignoreId : 'unique:categories,slug';

        return $request->validate([
            'name'        => 'required|string|max:100',
            'slug'        => 'nullable|string|max:100|' . $uniqueSlug,
            'description' => 'nullable|string',
            'image'       => 'nullable|image|max:2048',
            'sort_order'  => 'nullable|integer',
            'is_active'   => 'nullable|boolean',
        ]);
    }

    private function categoryAttributes(array $validated, Request $request, ?string $imagePath): array
    {
        return [
            'name'        => $validated['name'],
            'slug'        => !empty($validated['slug']) ? Str::slug($validated['slug']) : Str::slug($validated['name']),
            'description' => $validated['description'] ?? null,
            'image'       => $imagePath,
            'sort_order'  => $validated['sort_order'] ?? 0,
            'is_active'   => $request->boolean('is_active', true),
        ];
    }
}
