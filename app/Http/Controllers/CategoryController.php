<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Location;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class CategoryController extends Controller
{
    /**
     * Display a listing of categories for a location.
     */
    public function index(Location $location): Response
    {
        Gate::authorize('view', $location);

        // Load root categories with nested children recursively (up to 5 levels deep)
        $categories = $location->rootCategories()
            ->with(['children' => function ($query) {
                $query->orderBy('sort_order')->orderBy('name')
                    ->with(['children' => function ($query) {
                        $query->orderBy('sort_order')->orderBy('name')
                            ->with(['children' => function ($query) {
                                $query->orderBy('sort_order')->orderBy('name')
                                    ->with(['children' => function ($query) {
                                        $query->orderBy('sort_order')->orderBy('name')
                                            ->with(['children' => function ($query) {
                                                $query->orderBy('sort_order')->orderBy('name');
                                            }]);
                                    }]);
                            }]);
                    }]);
            }])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return Inertia::render('Locations/Categories/Index', [
            'location' => $location,
            'categories' => $categories,
            'can' => [
                'manageCategories' => Gate::allows('manageCategories', $location),
            ],
        ]);
    }

    /**
     * Show the form for creating a new category.
     */
    public function create(Location $location): Response
    {
        Gate::authorize('manageCategories', $location);

        $categories = $location->categories()->get();

        return Inertia::render('Locations/Categories/Create', [
            'location' => $location,
            'categories' => $categories,
        ]);
    }

    /**
     * Store a newly created category.
     */
    public function store(Request $request, Location $location)
    {
        Gate::authorize('manageCategories', $location);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'parent_id' => 'nullable|exists:categories,id',
            'custom_fields' => 'nullable|array',
            'custom_fields.*.name' => 'required|string',
            'custom_fields.*.type' => 'required|in:text,number,select,multiselect,date,boolean',
            'custom_fields.*.required' => 'boolean',
            'custom_fields.*.options' => 'nullable|array',
        ]);

        // Get the next sort order
        $maxSortOrder = $location->categories()
            ->where('parent_id', $validated['parent_id'] ?? null)
            ->max('sort_order');

        $category = $location->categories()->create([
            ...$validated,
            'sort_order' => ($maxSortOrder ?? -1) + 1,
        ]);

        return redirect()->route('locations.categories.index', $location)
            ->with('success', 'Category created successfully.');
    }

    /**
     * Display the specified category.
     */
    public function show(Location $location, Category $category): Response
    {
        Gate::authorize('view', $location);

        abort_if($category->location_id !== $location->id, 404);

        $category->load('children', 'parent');

        return Inertia::render('Locations/Categories/Show', [
            'location' => $location,
            'category' => $category,
            'fullPath' => $category->getFullPath(),
            'can' => [
                'manageCategories' => Gate::allows('manageCategories', $location),
            ],
        ]);
    }

    /**
     * Show the form for editing the specified category.
     */
    public function edit(Location $location, Category $category): Response
    {
        Gate::authorize('manageCategories', $location);

        abort_if($category->location_id !== $location->id, 404);

        $categories = $location->categories()
            ->where('id', '!=', $category->id)
            ->get();

        return Inertia::render('Locations/Categories/Edit', [
            'location' => $location,
            'category' => $category,
            'categories' => $categories,
        ]);
    }

    /**
     * Update the specified category.
     */
    public function update(Request $request, Location $location, Category $category)
    {
        Gate::authorize('manageCategories', $location);

        abort_if($category->location_id !== $location->id, 404);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'parent_id' => 'nullable|exists:categories,id',
            'custom_fields' => 'nullable|array',
            'custom_fields.*.name' => 'required|string',
            'custom_fields.*.type' => 'required|in:text,number,select,multiselect,date,boolean',
            'custom_fields.*.required' => 'boolean',
            'custom_fields.*.options' => 'nullable|array',
        ]);

        // Prevent setting self as parent
        if (isset($validated['parent_id']) && $validated['parent_id'] == $category->id) {
            return back()->withErrors(['parent_id' => 'A category cannot be its own parent.']);
        }

        $category->update($validated);

        return redirect()->route('locations.categories.index', $location)
            ->with('success', 'Category updated successfully.');
    }

    /**
     * Remove the specified category.
     */
    public function destroy(Location $location, Category $category)
    {
        Gate::authorize('manageCategories', $location);

        abort_if($category->location_id !== $location->id, 404);

        // Check if category has children
        if ($category->hasChildren()) {
            return back()->withErrors(['category' => 'Cannot delete a category that has subcategories.']);
        }

        // TODO: Check if category has items (will implement in Phase 6)

        $category->delete();

        return redirect()->route('locations.categories.index', $location)
            ->with('success', 'Category deleted successfully.');
    }

    /**
     * Move a category in the hierarchy or reorder.
     */
    public function move(Request $request, Location $location, Category $category)
    {
        Gate::authorize('manageInventory', $location);

        abort_if($category->location_id !== $location->id, 404);

        $validated = $request->validate([
            'parent_id' => 'nullable|exists:categories,id',
            'sort_order' => 'required|integer|min:0',
        ]);

        // Prevent setting self or descendant as parent
        if (isset($validated['parent_id'])) {
            if ($validated['parent_id'] == $category->id) {
                return back()->withErrors(['parent_id' => 'A category cannot be its own parent.']);
            }

            $descendants = $category->getDescendants();
            $descendantIds = array_map(fn($cat) => $cat->id, $descendants);

            if (in_array($validated['parent_id'], $descendantIds)) {
                return back()->withErrors(['parent_id' => 'A category cannot be moved under its own descendant.']);
            }
        }

        $category->update($validated);

        return back()->with('success', 'Category moved successfully.');
    }

    /**
     * Reorder categories via drag and drop.
     */
    public function reorder(Request $request, Location $location)
    {
        Gate::authorize('manageCategories', $location);

        $validated = $request->validate([
            'items' => 'required|array',
            'items.*.id' => 'required|exists:categories,id',
            'items.*.sort_order' => 'required|integer|min:0',
        ]);

        foreach ($validated['items'] as $item) {
            $category = Category::find($item['id']);
            if ($category && $category->location_id === $location->id) {
                $category->update(['sort_order' => $item['sort_order']]);
            }
        }

        return response()->json(['success' => true]);
    }
}
